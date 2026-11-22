<?php

declare(strict_types=1);

namespace Axitrace\OpenCart\Tests\Unit\Purchase;

use Axitrace\OpenCart\Core\Config\ExtensionConfig;
use Axitrace\OpenCart\Core\Purchase\PurchaseDecision;
use Axitrace\OpenCart\Core\Purchase\PurchaseEligibility;
use Axitrace\OpenCart\Tests\Support\OcFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The state machine over the captured status ids and default lists (T1 item 7: identical on all
 * four tags).
 *
 * @covers \Axitrace\OpenCart\Core\Purchase\PurchaseEligibility
 * @covers \Axitrace\OpenCart\Core\Purchase\PurchaseDecision
 */
final class PurchaseEligibilityTest extends TestCase
{
    private const PENDING = 1;
    private const PROCESSING = 2;
    private const COMPLETE = 5;
    private const CANCELED = 7;
    private const REFUNDED = 11;
    private const REVERSED = 12;

    /** @var list<int> */
    private array $defaultPurchase;

    protected function setUp(): void
    {
        $facts = OcFixtures::step('3.0.3.8', 'db-facts');
        $settings = self::flatten($facts);
        self::assertSame(['5', '1', '2', '12', '3'], $settings['config_processing_status'] ?? null, 'T1 captured the default processing statuses');

        $this->defaultPurchase = PurchaseEligibility::effectivePurchaseStatuses(
            [],
            array_map('intval', $settings['config_processing_status']),
            array_values(array_map('intval', (array) ($settings['config_complete_status'] ?? []))),
            ExtensionConfig::DEFAULT_REFUND_STATUSES,
            ExtensionConfig::DEFAULT_CANCEL_STATUSES
        );
    }

    public function testDefaultPurchaseStatusesFollowOpenCartMinusRefundAndCancelLists(): void
    {
        self::assertSame([5, 1, 2, 3], $this->defaultPurchase, 'Reversed (12) is a refund status, never a purchase status');
    }

    /**
     * @return array<string, array{int, string, bool, ?list<int>, string}>
     */
    public function matrix(): array
    {
        return [
            'COD at placement (Pending)' => [self::PENDING, 'cod', false, null, PurchaseDecision::SEND_STATUS],
            'bank transfer Pending with defaults (D8)' => [self::PENDING, 'bank_transfer', false, null, PurchaseDecision::SEND_STATUS],
            'bank transfer Pending unticked' => [self::PENDING, 'bank_transfer', false, [2, 3, 5], PurchaseDecision::NONE],
            'bank transfer then Processing' => [self::PROCESSING, 'bank_transfer', false, [2, 3, 5], PurchaseDecision::SEND_STATUS],
            'COD Pending unticked: COD list' => [self::PENDING, 'cod', false, [2, 3, 5], PurchaseDecision::SEND_COD],
            'claimed, Complete' => [self::COMPLETE, 'cod', true, null, PurchaseDecision::NONE],
            'Refunded before send' => [self::REFUNDED, 'cod', false, null, PurchaseDecision::VOID],
            'Reversed before send' => [self::REVERSED, 'bank_transfer', false, null, PurchaseDecision::VOID],
            'Canceled before send' => [self::CANCELED, 'cod', false, null, PurchaseDecision::VOID],
            'Refunded after send' => [self::REFUNDED, 'cod', true, null, PurchaseDecision::REFUND],
            'Canceled after send' => [self::CANCELED, 'cod', true, null, PurchaseDecision::CANCEL],
            'unknown code, status outside the list' => [self::PENDING, 'paypal', false, [2, 3, 5], PurchaseDecision::NONE],
            'missing order status (0)' => [0, 'cod', false, null, PurchaseDecision::NONE],
        ];
    }

    /**
     * @dataProvider matrix
     *
     * @param list<int>|null $configured null = follow OpenCart
     */
    public function testDecides(int $status, string $paymentCode, bool $claimed, ?array $configured, string $expected): void
    {
        $purchase = $configured === null
            ? $this->defaultPurchase
            : PurchaseEligibility::effectivePurchaseStatuses($configured, [], [], ExtensionConfig::DEFAULT_REFUND_STATUSES, ExtensionConfig::DEFAULT_CANCEL_STATUSES);

        self::assertSame($expected, (new PurchaseEligibility())->decide(
            $status,
            $paymentCode,
            $claimed,
            $purchase,
            ExtensionConfig::DEFAULT_COD_CODES,
            ExtensionConfig::DEFAULT_REFUND_STATUSES,
            ExtensionConfig::DEFAULT_CANCEL_STATUSES
        ));
    }

    public function testRefundListTakesPrecedenceOverAMerchantPurchaseList(): void
    {
        $purchase = PurchaseEligibility::effectivePurchaseStatuses([11, 2], [], [], [11], []);

        self::assertSame([2], $purchase);
        self::assertSame(PurchaseDecision::VOID, (new PurchaseEligibility())->decide(11, 'cod', false, [11, 2], ['cod'], [11], []));
    }

    /**
     * @param array<string, mixed> $facts
     *
     * @return array<string, mixed>
     */
    private static function flatten(array $facts): array
    {
        $settings = [];
        foreach ($facts['settings'] as $row) {
            $decoded = json_decode((string) $row['value'], true);
            $settings[(string) $row['key']] = is_array($decoded) ? $decoded : $row['value'];
        }

        return $settings;
    }
}
