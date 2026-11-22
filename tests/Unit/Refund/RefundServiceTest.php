<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Refund;

use Axitrace\OpenCart\Core\Adapter\HttpResponse;
use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Refund\ReturnRecord;
use Axitrace\OpenCart\Tests\Support\FakeRequest;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use Axitrace\OpenCart\Tests\Support\Pipeline;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Axitrace\OpenCart\Core\Refund\RefundService
 * @covers \Axitrace\OpenCart\Core\Refund\RefundLedger
 * @covers \Axitrace\OpenCart\Core\Refund\RefundSender
 * @covers \Axitrace\OpenCart\Core\Normalizer\RefundEventNormalizer
 */
final class RefundServiceTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public function returns(): array
    {
        // Return action "Refunded": 1 on 3.0.3.8, 4 on 4.1.0.4 (T1 deviation 1).
        return ['3.0.3.8' => ['3.0.3.8', 1], '4.1.0.4' => ['4.1.0.4', 4]];
    }

    /**
     * @dataProvider returns
     */
    public function testReturnThenRefundedStatusSumToTheOrderTotal(string $tag, int $refundedAction): void
    {
        $p = $this->sentBankTransfer($tag, [ExtensionConfig::RETURN_ACTION_IDS => (string) $refundedAction]);
        $return = OcFixtures::step($tag, 'e-return-refunded')['order_after_step']['returns'][0];

        $record = new ReturnRecord((int) $return['return_id'], (int) $return['order_id'], (int) $return['product_id'], (int) $return['quantity'], (int) $return['return_action_id']);
        $p->refunds->onReturn($record);
        $p->refunds->onReturn($record);
        $p->purchases->onHistory(2, 11);

        $urls = $p->http->urls();
        self::assertSame(['https://stat.axitrace.com/v1/plugin/pixel', 'https://stat.axitrace.com/v1/refund', 'https://stat.axitrace.com/v1/refund'], $urls);
        $line = $p->http->body(1);
        self::assertSame(sprintf('opencart:2:return:%d', $record->returnId()), $line['refundId']);
        self::assertSame([['sku' => 'product 11', 'externalId' => 'opencart:40', 'quantity' => 1, 'amount' => $line['amount']]], $line['lines']);
        $rest = $p->http->body(2);
        self::assertSame('opencart:2:state:11', $rest['refundId']);
        self::assertSame(131.2, round($line['amount'] + $rest['amount'], 2));
        self::assertSame('refunded', $p->row(2)['refund_state']);
    }

    public function testCanceledOnASentOrderIsACancellation(): void
    {
        $p = $this->sentBankTransfer('4.1.0.4');

        $p->purchases->onHistory(2, 7);

        $body = $p->http->body(1);
        self::assertTrue($body['isCancellation']);
        self::assertSame('opencart:2:state:7', $body['refundId']);
        self::assertSame('cancelled', $p->row(2)['refund_state']);
    }

    public function testAReturnActionOutsideTheListSendsNothing(): void
    {
        $p = $this->sentBankTransfer('4.1.0.4', [ExtensionConfig::RETURN_ACTION_IDS => '4']);

        $p->refunds->onReturn(new ReturnRecord(3, 2, 40, 1, 1));

        self::assertCount(1, $p->http->requests, 'action 1 is "Waiting for return" on 4.1.0.4');
    }

    public function testReturnsRefundOffSendsNothing(): void
    {
        $p = $this->sentBankTransfer('3.0.3.8', [ExtensionConfig::RETURNS_REFUND => '0']);

        $p->refunds->onReturn(new ReturnRecord(1, 2, 40, 1, 1));

        self::assertCount(1, $p->http->requests);
    }

    public function testWithoutASecretKeyNothingIsSent(): void
    {
        $p = (new Pipeline())->enable(0, Pipeline::PK, '');
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->purchases->onHistory(1, 1);

        $p->purchases->onHistory(1, 11);

        self::assertCount(1, $p->http->requests);
        self::assertStringContainsString('no secret key', implode("\n", $p->logger->messages('info')));
    }

    public function testAnUnreachableRefundIsQueuedAndARejectedKeyIsParked(): void
    {
        $p = $this->sentBankTransfer('3.0.3.8');
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $p->purchases->onHistory(2, 11);
        self::assertSame(['queued'], array_column(array_slice($p->queueRows(), -1), 'status'));

        $q = $this->sentBankTransfer('3.0.3.8');
        $q->http->willAnswer(new HttpResponse(401));
        $q->purchases->onHistory(2, 11);
        self::assertSame('parked', $q->queueRows()[0]['status']);
        self::assertSame('refund', $q->queueRows()[0]['endpoint']);
    }

    public function testARefusedPurchaseGetsNoRefund(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(new HttpResponse(400, [], 'eventSalt required'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->purchases->onHistory(1, 1);
        self::assertSame('dead', $p->queueRows()[0]['status']);

        $p->purchases->onHistory(1, 11);

        self::assertSame(['https://stat.axitrace.com/v1/plugin/pixel'], $p->http->urls(), 'AxiTrace never got the purchase: nothing to refund');
    }

    public function testAClaimedPurchaseWithoutAQueueRowIsStillRefunded(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->db->failOn = 'INSERT INTO `oc_axitrace_failed_event`';
        $p->purchases->onHistory(1, 1);
        $p->db->failOn = '';

        $p->purchases->onHistory(1, 11);

        self::assertSame('https://stat.axitrace.com/v1/refund', $p->http->urls()[1], 'only a refused purchase (a dead row) skips the refund');
    }

    public function testAPurchaseWaitingInTheQueueCanBeRefunded(): void
    {
        $p = (new Pipeline())->enable();
        $p->http->willAnswer(HttpResponse::transportError('timeout'));
        $p->orders->add(OcFixtures::order('3.0.3.8', 'a-cod-order'));
        $p->purchases->onHistory(1, 1);

        $p->purchases->onHistory(1, 11);

        self::assertSame('https://stat.axitrace.com/v1/refund', $p->http->urls()[1]);
    }

    /**
     * @param array<string, string> $extra
     */
    private function sentBankTransfer(string $tag, array $extra = []): Pipeline
    {
        $p = (new Pipeline(strpos($tag, '4.') === 0))->enable(0, Pipeline::PK, Pipeline::SK, $extra);
        $p->orders->add(OcFixtures::order($tag, 'b2-admin-status-processing'));
        $p->snapshots->onOrderAdded(2, 0, new FakeRequest());
        $p->purchases->onHistory(2, 2);
        self::assertCount(1, $p->http->requests);

        return $p;
    }
}
