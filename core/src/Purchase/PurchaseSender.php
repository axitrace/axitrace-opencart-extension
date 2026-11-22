<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

use Axitrace\OpenCart\Core\Config\DeliveryHealth;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\StoreCredentials;
use Axitrace\OpenCart\Core\Http\DeliveryOutcome;
use Axitrace\OpenCart\Core\Http\DeliveryResult;
use Axitrace\OpenCart\Core\Http\IngestionClient;
use Axitrace\OpenCart\Core\Http\SecretKeyRejectedException;

/**
 * Delivers one purchase payload for a store: resolves that store's endpoint and secret key at the
 * moment of sending (the queue never stores the key), strips the costs when there is no key,
 * resends once without key and costs when AxiTrace rejects the key, and records the outcome for
 * the admin page (last success, cost-key state, failures). Used by the history event (first
 * attempt) and the retry runner (later attempts), so both follow the same rules.
 */
final class PurchaseSender
{
    public const FAILURE_SECRET_KEY_REJECTED = 'secret_key_rejected';
    public const FAILURE_PUBLIC_KEY_REJECTED = 'public_key_rejected';
    public const FAILURE_PAYLOAD_REJECTED = 'payload_rejected';
    public const FAILURE_DELIVERY = 'delivery_failed';
    public const FAILURE_QUEUE_WRITE = 'queue_write_failed';

    private IngestionClient $client;

    private StoreCredentials $credentials;

    private FailureRecorder $failures;

    private DeliveryHealth $health;

    public function __construct(IngestionClient $client, StoreCredentials $credentials, FailureRecorder $failures, DeliveryHealth $health)
    {
        $this->client = $client;
        $this->credentials = $credentials;
        $this->failures = $failures;
        $this->health = $health;
    }

    /**
     * @param array<string, mixed> $payload a purchase as built by the normalizer (may hold costs)
     */
    public function send(array $payload, int $storeId): DeliveryResult
    {
        $secretKey = $this->credentials->secretKeyValue($storeId);
        if ($secretKey === '') {
            $payload = IngestionClient::withoutUnitCosts($payload);
        }

        $apiBaseUrl = $this->credentials->endpoints($storeId)->apiBaseUrl();
        $orderId = isset($payload['orderId']) && is_scalar($payload['orderId']) ? (string) $payload['orderId'] : '?';

        try {
            $result = $this->client->sendPixel($apiBaseUrl, $payload, $secretKey);
            $keyUsed = $secretKey !== '';
        } catch (SecretKeyRejectedException $e) {
            // Never the key itself in a message, not even a prefix.
            $this->failures->record(
                self::FAILURE_SECRET_KEY_REJECTED,
                sprintf('AxiTrace rejected the secret key (HTTP 401) for order %s. Check that it is the secret key of the same workspace as the public key; purchases are sent without product costs until it is fixed.', $orderId),
                $storeId
            );
            $result = $this->client->sendPixel($apiBaseUrl, IngestionClient::withoutUnitCosts($payload), '');
            $keyUsed = false;
        }

        $this->record($result, $storeId, $orderId, $keyUsed);

        return $result;
    }

    private function record(DeliveryResult $result, int $storeId, string $orderId, bool $keyUsed): void
    {
        switch ($result->outcome()) {
            case DeliveryOutcome::SENT:
                $this->health->recordSuccess($storeId, $keyUsed, $result->costKeyHeader());
                // The key works again for the store; the per-order failures go only with their own order.
                $this->failures->clear(self::FAILURE_PUBLIC_KEY_REJECTED, $storeId);
                $this->failures->clearSubject(self::FAILURE_DELIVERY, $orderId, $storeId);
                $this->failures->clearSubject(self::FAILURE_QUEUE_WRITE, $orderId, $storeId);
                if ($keyUsed) {
                    $this->failures->clear(self::FAILURE_SECRET_KEY_REJECTED, $storeId);
                }
                break;
            case DeliveryOutcome::PUBLIC_KEY_REJECTED:
                $this->failures->record(
                    self::FAILURE_PUBLIC_KEY_REJECTED,
                    sprintf('AxiTrace rejected the public key (HTTP 401) for order %s. Copy the public key of your workspace again; purchases are not tracked until it is fixed.', $orderId),
                    $storeId
                );
                break;
            case DeliveryOutcome::REJECTED:
                $this->failures->record(
                    self::FAILURE_PAYLOAD_REJECTED,
                    sprintf('AxiTrace refused the purchase of order %s (%s); it is not retried.', $orderId, $result->error()),
                    $storeId,
                    false,
                    $orderId
                );
                break;
            default:
                $this->failures->record(
                    self::FAILURE_DELIVERY,
                    sprintf('The purchase of order %s could not be delivered (%s); it is retried later.', $orderId, $result->error()),
                    $storeId,
                    false,
                    $orderId
                );
        }
    }
}
