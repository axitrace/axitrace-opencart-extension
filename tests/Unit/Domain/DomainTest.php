<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Domain;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Domain\DomainProof;
use Axitrace\OpenCart\Core\Domain\StoreDomainClaimer;
use Axitrace\OpenCart\Core\Domain\StoreDomainClaimTrigger;
use Axitrace\OpenCart\Core\Domain\StoreDomainStatus;
use Axitrace\OpenCart\Core\Domain\StoreHosts;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Tests\Support\FakeStoreHosts;
use Axitrace\OpenCart\Tests\Support\Pipeline;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Domain\DomainProof
 * @covers \Axitrace\OpenCart\Core\Domain\StoreDomainClaimer
 * @covers \Axitrace\OpenCart\Core\Domain\StoreDomainClaimTrigger
 * @covers \Axitrace\OpenCart\Core\Domain\StoreDomainStatus
 * @covers \Axitrace\OpenCart\Core\Domain\StoreHosts
 */
final class DomainTest extends TestCase
{
    /** A nonce in the server's format: 43 base64url characters (StoreDomainClaimService). */
    private const NONCE = 'Zx3_nonce-AbCdEfGhIjKlMnOpQrStUvWxYz0123456789';

    public function testSignatureMatchesTheServerProverForAFixedVector(): void
    {
        // hash_hmac('sha256', nonce|host|public key, secret key), event-worker StoreDomainProofFetcher::signature().
        self::assertSame(
            '4762e70c7371c1bec7730835ae4578425708c80d2b9653a701e8dbf8fa725068',
            DomainProof::signature(Pipeline::SK, self::NONCE, 'shop.example.com', Pipeline::PK)
        );
    }

    public function testProofBodyCarriesExactlyTheAllowedKeys(): void
    {
        $p = (new Pipeline())->enable();
        $proof = new DomainProof($p->credentials);
        $store = StoreHosts::fromUrls(0, ['https://Shop.Example.com/', 'http://shop.example.com/']);

        $answer = $proof->answer(self::NONCE, $store, 'shop.example.com:443');
        $body = json_decode($answer['body'], true);

        self::assertSame(200, $answer['status']);
        self::assertSame(['axitrace_domain_proof', 'public_key', 'nonce', 'platform', 'signature'], array_keys($body));
        self::assertSame('opencart', $body['platform']);
        self::assertSame(DomainProof::signature(Pipeline::SK, self::NONCE, 'shop.example.com', Pipeline::PK), $body['signature']);

        $forged = json_decode($proof->answer(self::NONCE, $store, 'evil.example.net')['body'], true);
        self::assertSame($body['signature'], $forged['signature'], 'a forged Host header is signed for the store\'s own host');
    }

    public function testProofRefusals(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, '');
        $proof = new DomainProof($p->credentials);
        $store = StoreHosts::fromUrls(0, ['https://shop.example.com/']);

        self::assertSame(400, $proof->answer('bad nonce!', $store, 'shop.example.com')['status']);
        self::assertSame(400, $proof->answer(['x'], $store, 'shop.example.com')['status']);
        self::assertSame(['status' => 404, 'body' => '{"error":"not_configured"}'], $proof->answer(self::NONCE, StoreHosts::fromUrls(5, ['https://b.example.com/']), 'b.example.com'), 'no public key: no proof');
    }

    public function testProofWithoutASecretKeyIsUnsigned(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, '');
        $answer = (new DomainProof($p->credentials))->answer(self::NONCE, StoreHosts::fromUrls(0, ['https://shop.example.com/']), 'shop.example.com');

        self::assertSame(200, $answer['status']);
        self::assertSame(
            ['axitrace_domain_proof' => 1, 'public_key' => Pipeline::PK, 'nonce' => self::NONCE, 'platform' => 'opencart'],
            json_decode($answer['body'], true)
        );
    }

    public function testClaimGroupsStoresByKeysAndStoresTheAnswerPerStore(): void
    {
        $p = (new Pipeline())->enable(0)->enable(1)->enable(2, Pipeline::PK_2, '');
        $p->http->willAnswer(
            new HttpResponse(200, [], (string) json_encode(['success' => true, 'hosts' => [
                ['host' => 'shop.example.com', 'status' => 'verified', 'reason' => null, 'browser_events_rejected' => false],
                ['host' => 'two.example.com', 'status' => 'pending', 'reason' => 'proof_http_status', 'browser_events_rejected' => false],
            ]])),
            new HttpResponse(422, [], '{"success":false,"error":"host_taken"}')
        );
        $claimer = $this->claimer($p, [
            StoreHosts::fromUrls(0, ['https://shop.example.com/']),
            StoreHosts::fromUrls(1, ['https://two.example.com/']),
            StoreHosts::fromUrls(2, ['https://three.example.com/']),
            StoreHosts::fromUrls(3, ['https://four.example.com/']),
            StoreHosts::fromUrls(4, ['https://example.com/shop/']),
        ]);

        $statuses = $claimer->claimAll();

        self::assertCount(2, $p->http->requests, 'stores 0 and 1 share their keys: one claim');
        self::assertSame('https://axitrace.com/api/public/store-domains/claim', $p->http->requests[0]['url']);
        self::assertSame('AxiTrace-OpenCart/' . \Axitrace\OpenCart\Core\Version::EXTENSION, $p->http->requests[0]['headers']['User-Agent']);
        self::assertSame(['public_key' => Pipeline::PK, 'platform' => 'opencart', 'hosts' => ['shop.example.com', 'two.example.com']], $p->http->body(0));
        self::assertArrayNotHasKey('Authorization', $p->http->requests[1]['headers'], 'store 2 has no secret key');
        self::assertTrue($statuses[0]->isVerified());
        self::assertFalse($statuses[1]->isVerified());
        self::assertSame('host_taken', $statuses[2]->error());
        self::assertSame(StoreDomainStatus::ERROR_NO_PUBLIC_KEY, $statuses[3]->error());
        self::assertSame(StoreDomainStatus::ERROR_NO_PUBLIC_KEY, $statuses[4]->error());
        $last = $claimer->lastStatus(0);
        self::assertNotNull($last);
        self::assertSame('verified', $last->hosts()[0]['status']);
    }

    public function testAStoreInASubdirectoryIsNotClaimed(): void
    {
        $p = (new Pipeline())->enable(0);
        $statuses = $this->claimer($p, [StoreHosts::fromUrls(0, ['https://example.com/shop/'])])->claimAll();

        self::assertSame([], $p->http->requests);
        self::assertSame(StoreDomainStatus::ERROR_SUBDIRECTORY, $statuses[0]->error());
    }

    public function testDevOverrideMovesTheClaimHost(): void
    {
        $p = (new Pipeline())->enable(0);
        $p->environment = new \Axitrace\OpenCart\Tests\Support\FakeEnvironment(true, ['AXITRACE_DEV_ADMIN_BASE_URL' => 'http://axi-e2e-oc-admin:8000']);
        $credentials = new \Axitrace\OpenCart\Core\Config\StoreCredentials($p->config, $p->vault, new \Axitrace\OpenCart\Core\Config\EndpointResolver($p->environment, new \Axitrace\OpenCart\Core\Config\TrackingDomainPolicy(new \Axitrace\OpenCart\Tests\Support\FakeHostResolver())));
        $claimer = new StoreDomainClaimer(new FakeStoreHosts([StoreHosts::fromUrls(0, ['http://localhost:8391/'])]), $credentials, $p->state, $p->http, $p->failures, $p->clock);

        $claimer->claimAll();

        self::assertSame('http://axi-e2e-oc-admin:8000/api/public/store-domains/claim', $p->http->requests[0]['url']);
    }

    public function testUnreachableIsRecordedAndTriedAgainTomorrow(): void
    {
        $p = (new Pipeline())->enable(0);
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $claimer = $this->claimer($p, [StoreHosts::fromUrls(0, ['https://shop.example.com/'])]);
        $trigger = new StoreDomainClaimTrigger($p->state, $claimer, $p->scheduler, $p->clock);

        self::assertTrue($trigger->maybeSchedule(false), 'never claimed: claims at the first request');
        self::assertFalse($trigger->maybeSchedule(false), 'due time taken before the claim runs');
        $p->scheduler->runAll();

        $last = $claimer->lastStatus(0);
        self::assertNotNull($last);
        self::assertSame(StoreDomainStatus::ERROR_UNREACHABLE, $last->error());
        self::assertSame((string) ($p->clock->now()->getTimestamp() + 86400), $p->state->get(StateStore::CLAIM_DUE_AT));
        $trigger->claimSoon();
        self::assertTrue($trigger->maybeSchedule(false));
    }

    public function testHostNormalization(): void
    {
        self::assertSame('shop.example.com', StoreHosts::normalizeHost('HTTPS://Shop.Example.com.:8443/path'));
        self::assertSame('', StoreHosts::normalizeHost('not a host'));
        self::assertFalse(StoreHosts::fromUrls(0, ['https://shop.example.com/'])->inSubdirectory());
        self::assertTrue(StoreHosts::fromUrls(0, ['https://example.com/shop/'])->inSubdirectory());
    }

    /**
     * @param list<StoreHosts> $stores
     */
    private function claimer(Pipeline $p, array $stores): StoreDomainClaimer
    {
        return new StoreDomainClaimer(new FakeStoreHosts($stores), $p->credentials, $p->state, $p->http, $p->failures, $p->clock);
    }
}
