<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Domain;

use Axitrace\OpenCart\Core\Adapter\ClockInterface;
use Axitrace\OpenCart\Core\Adapter\HttpTransportInterface;
use Axitrace\OpenCart\Core\Adapter\StoreHostsReaderInterface;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\StoreCredentials;
use Axitrace\OpenCart\Core\Install\StateStore;
use Axitrace\OpenCart\Core\Version;
use Axitrace\OpenCart\Core\Support\ErrorText;

/**
 * Claims the storefront domains of the shop for its AxiTrace workspace (T14), so the domain is
 * verified without any DNS change: `POST <claim base>/api/public/store-domains/claim` (axitrace.com,
 * or AXITRACE_DEV_ADMIN_BASE_URL with the developer override) with the public key, platform
 * "opencart" and the store hosts; with the secret key as HTTP Basic. Stores are grouped by their
 * keys (at most 10 hosts per claim). AxiTrace then fetches {@see DomainProof} on each host; its
 * answer per host is stored per store in `domain_status` for the admin page.
 *
 * Runs on settings save, from "Verify store domain", and once a day ({@see StoreDomainClaimTrigger}).
 * A store in a subdirectory is not claimed (the proof must be at the root of the host). Never throws.
 */
final class StoreDomainClaimer
{
    public const CLAIM_PATH = '/api/public/store-domains/claim';
    public const MAX_HOSTS_PER_CLAIM = 10;
    public const CONNECT_TIMEOUT_SECONDS = 5;
    public const TOTAL_TIMEOUT_SECONDS = 20;
    public const INTERVAL_SECONDS = 86400;
    public const FAILURE_CODE = 'store_domain_claim';

    private StoreHostsReaderInterface $stores;
    private StoreCredentials $credentials;
    private StateStore $state;
    private HttpTransportInterface $transport;
    private FailureRecorder $failures;
    private ClockInterface $clock;

    public function __construct(
        StoreHostsReaderInterface $stores,
        StoreCredentials $credentials,
        StateStore $state,
        HttpTransportInterface $transport,
        FailureRecorder $failures,
        ClockInterface $clock
    ) {
        $this->stores = $stores;
        $this->credentials = $credentials;
        $this->state = $state;
        $this->transport = $transport;
        $this->failures = $failures;
        $this->clock = $clock;
    }

    /**
     * Claims the hosts of every store now and stores the outcome per store.
     *
     * @return array<int, StoreDomainStatus> keyed by store id
     */
    public function claimAll(): array
    {
        try {
            $statuses = $this->claimStores($this->stores->stores());
            $this->state->set(StateStore::CLAIM_DUE_AT, (string) ($this->clock->now()->getTimestamp() + self::INTERVAL_SECONDS));
            $this->failures->clearGlobal(self::FAILURE_CODE);

            return $statuses;
        } catch (\Throwable $e) {
            $this->failures->recordGlobal(self::FAILURE_CODE, sprintf('The store domain could not be verified (%s: %s); it is tried again within a day.', get_class($e), ErrorText::message($e)));

            return [];
        }
    }

    public function lastStatus(int $storeId): ?StoreDomainStatus
    {
        return StoreDomainStatus::fromJson($this->state->get(StateStore::DOMAIN_STATUS, $storeId));
    }

    /**
     * @param list<StoreHosts> $stores
     *
     * @return array<int, StoreDomainStatus>
     */
    private function claimStores(array $stores): array
    {
        $now = $this->clock->now()->getTimestamp();
        $statuses = [];

        /** @var array<string, array{public_key: string, secret_key: string, stores: list<StoreHosts>, claim_url: string}> $groups */
        $groups = [];
        foreach ($stores as $store) {
            $publicKey = $this->credentials->publicKey($store->storeId());
            $error = null;
            if ($publicKey === '') {
                $error = StoreDomainStatus::ERROR_NO_PUBLIC_KEY;
            } elseif ($store->hosts() === []) {
                $error = StoreDomainStatus::ERROR_NO_STORE_HOST;
            } elseif ($store->inSubdirectory()) {
                $error = StoreDomainStatus::ERROR_SUBDIRECTORY;
            }
            if ($error !== null) {
                $statuses[$store->storeId()] = $this->write($store->storeId(), new StoreDomainStatus($now, [], $error));
                continue;
            }

            $secretKey = $this->credentials->secretKeyValue($store->storeId());
            $claimUrl = $this->credentials->endpoints($store->storeId(), false)->claimBaseUrl() . self::CLAIM_PATH;
            $key = $publicKey . '|' . $secretKey . '|' . $claimUrl;
            if (!isset($groups[$key])) {
                $groups[$key] = ['public_key' => $publicKey, 'secret_key' => $secretKey, 'stores' => [], 'claim_url' => $claimUrl];
            }
            $groups[$key]['stores'][] = $store;
        }

        foreach ($groups as $group) {
            $hosts = [];
            foreach ($group['stores'] as $store) {
                foreach ($store->hosts() as $host) {
                    $hosts[] = $host;
                }
            }

            $answered = [];
            $errors = [];
            foreach (array_chunk(array_values(array_unique($hosts)), self::MAX_HOSTS_PER_CLAIM) as $chunk) {
                $result = $this->claim($group['claim_url'], $group['public_key'], $group['secret_key'], $chunk);
                foreach ($chunk as $host) {
                    if ($result['error'] !== null) {
                        $errors[$host] = $result['error'];
                    }
                }
                foreach ($result['hosts'] as $entry) {
                    $answered[$entry['host']] = $entry;
                }
            }

            foreach ($group['stores'] as $store) {
                $previous = $this->lastStatus($store->storeId());
                $entries = [];
                $error = null;
                foreach ($store->hosts() as $host) {
                    $error = $error ?? ($errors[$host] ?? null);
                    $entry = $answered[$host] ?? ($previous !== null ? $previous->host($host) : null);
                    if ($entry !== null) {
                        $entries[] = $entry;
                    }
                }
                $statuses[$store->storeId()] = $this->write($store->storeId(), new StoreDomainStatus($now, $entries, $error));
            }
        }

        return $statuses;
    }

    /**
     * @param list<string> $hosts
     *
     * @return array{hosts: list<array{host: string, status: string, reason: string|null, browser_events_rejected: bool}>, error: string|null}
     */
    private function claim(string $claimUrl, string $publicKey, string $secretKey, array $hosts): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'AxiTrace-OpenCart/' . Version::EXTENSION,
        ];
        if ($secretKey !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($secretKey . ':');
        }

        $body = (string) json_encode(
            ['public_key' => $publicKey, 'platform' => DomainProof::PLATFORM, 'hosts' => $hosts],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        $response = $this->transport->post($claimUrl, $headers, $body, self::CONNECT_TIMEOUT_SECONDS, self::TOTAL_TIMEOUT_SECONDS);
        if ($response->isTransportError()) {
            $this->failures->recordGlobal(self::FAILURE_CODE . '_unreachable', sprintf('Store domain verification: AxiTrace could not be reached (%s); it is tried again within a day.', substr($response->error(), 0, 200)));

            return ['hosts' => [], 'error' => StoreDomainStatus::ERROR_UNREACHABLE];
        }
        $this->failures->clearGlobal(self::FAILURE_CODE . '_unreachable');

        $json = json_decode($response->body(), true);
        if ($response->status() !== 200 || !is_array($json) || ($json['success'] ?? false) !== true || !isset($json['hosts']) || !is_array($json['hosts'])) {
            $error = is_array($json) && isset($json['error']) && is_string($json['error']) && preg_match('/^[a-z0-9_]{1,64}$/', $json['error']) === 1
                ? $json['error']
                : 'http_' . $response->status();

            return ['hosts' => [], 'error' => $error];
        }

        return ['hosts' => StoreDomainStatus::hostsOf($json['hosts']), 'error' => null];
    }

    private function write(int $storeId, StoreDomainStatus $status): StoreDomainStatus
    {
        $this->state->set(StateStore::DOMAIN_STATUS, $status->toJson(), $storeId);

        return $status;
    }
}
