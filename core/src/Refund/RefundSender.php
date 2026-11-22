<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Refund;

use Axitrace\OpenCart\Core\Config\DeliveryHealth;
use Axitrace\OpenCart\Core\Config\FailureRecorder;
use Axitrace\OpenCart\Core\Config\StoreCredentials;
use Axitrace\OpenCart\Core\Http\DeliveryOutcome;
use Axitrace\OpenCart\Core\Http\DeliveryResult;
use Axitrace\OpenCart\Core\Http\IngestionClient;
use Axitrace\OpenCart\Core\Http\SecretKeyRejectedException;
use Axitrace\OpenCart\Core\Purchase\PurchaseSender;

/**
 * Delivers one refund body for a store (`POST /v1/refund`), for the first attempt and the retry
 * runner: reads that store's endpoint and secret key at the moment of sending, names the store's
 * workspace (`workspace_public_key`) and records the outcome. Refunds are profit data: without a
 * key nothing is sent, and a rejected key is never retried on its own (the caller parks the refund
 * for "Retry now").
 */
final class RefundSender
{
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
     * @param array<string, mixed> $body
     *
     * @throws SecretKeyRejectedException when AxiTrace rejected the key (recorded for the banner)
     */
    public function send(array $body, int $storeId): DeliveryResult
    {
        $secretKey = $this->credentials->secretKeyValue($storeId);
        if ($secretKey === '') {
            return DeliveryResult::retry('no secret key configured: refunds are sent with the secret key only');
        }

        $publicKey = $this->credentials->publicKey($storeId);
        if ($publicKey !== '' && !isset($body['workspace_public_key'])) {
            $body['workspace_public_key'] = $publicKey;
        }

        $refundId = isset($body['refundId']) && is_scalar($body['refundId']) ? (string) $body['refundId'] : '?';
        $apiBaseUrl = $this->credentials->endpoints($storeId)->apiBaseUrl();

        try {
            $result = $this->client->sendRefund($apiBaseUrl, $body, $secretKey);
        } catch (SecretKeyRejectedException $e) {
            $this->failures->record(
                PurchaseSender::FAILURE_SECRET_KEY_REJECTED,
                sprintf('AxiTrace rejected the secret key (HTTP 401) for the refund %s. Check that it is the secret key of the same workspace as the public key; the refund waits in the delivery log until you enter a valid key and click Retry now.', $refundId),
                $storeId
            );

            throw $e;
        }

        switch ($result->outcome()) {
            case DeliveryOutcome::SENT:
                $this->health->recordSuccess($storeId, true, $result->costKeyHeader());
                $this->failures->clearSubject(PurchaseSender::FAILURE_DELIVERY, $refundId, $storeId);
                $this->failures->clear(PurchaseSender::FAILURE_SECRET_KEY_REJECTED, $storeId);
                break;
            case DeliveryOutcome::RETRY:
                $this->failures->record(
                    PurchaseSender::FAILURE_DELIVERY,
                    sprintf('The refund %s could not be delivered (%s); it is retried later.', $refundId, $result->error()),
                    $storeId,
                    false,
                    $refundId
                );
                break;
            default:
                $this->failures->record(
                    PurchaseSender::FAILURE_PAYLOAD_REJECTED,
                    sprintf('AxiTrace refused the refund %s (%s); it is not retried.', $refundId, $result->error()),
                    $storeId,
                    false,
                    $refundId
                );
        }

        return $result;
    }
}
