<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Domain;

use Axitrace\OpenCart\Core\Config\StoreCredentials;

/**
 * The store domain proof AxiTrace fetches after a claim (T14):
 * `https://<host>/index.php?route=extension/axitrace/proof&nonce=<nonce>` (server constant
 * StoreDomainVerification::OpenCartExtension->proofPathPrefix()).
 *
 * The answer names the public key of the store the URL belongs to and echoes the nonce; with a
 * secret key it adds hex(HMAC-SHA256(secret key, nonce|host|public key)) for a host the store
 * claims. The body carries exactly these keys: AxiTrace refuses any other. No public key: 404.
 * The secret key is optional: without it the proof is unsigned, which AxiTrace accepts for a
 * claim that was also sent without it (see {@see StoreDomainClaimer}).
 */
final class DomainProof
{
    public const PLATFORM = 'opencart';
    /** AxiTrace nonces are 43 base64url characters (32 random bytes); accept the safe alphabet. */
    public const NONCE_PATTERN = '/^[A-Za-z0-9_-]{16,128}$/';

    public const HEADERS = [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, private, max-age=0',
        'Pragma' => 'no-cache',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    private StoreCredentials $credentials;

    public function __construct(StoreCredentials $credentials)
    {
        $this->credentials = $credentials;
    }

    /**
     * @param mixed $nonce the `nonce` query parameter
     *
     * @return array{status: int, body: string}
     */
    public function answer($nonce, StoreHosts $store, string $requestHost): array
    {
        if (!is_string($nonce) || preg_match(self::NONCE_PATTERN, $nonce) !== 1) {
            return self::json(400, ['error' => 'invalid_nonce']);
        }

        $publicKey = $this->credentials->publicKey($store->storeId());
        if ($publicKey === '') {
            return self::json(404, ['error' => 'not_configured']);
        }

        $body = [
            'axitrace_domain_proof' => 1,
            'public_key' => $publicKey,
            'nonce' => $nonce,
            'platform' => self::PLATFORM,
        ];

        $secretKey = $this->credentials->secretKeyValue($store->storeId());
        $host = self::signedHost($store, $requestHost);
        if ($secretKey !== '' && $host !== '') {
            $body['signature'] = self::signature($secretKey, $nonce, $host, $publicKey);
        }

        return self::json(200, $body);
    }

    /** Port of the server's StoreDomainProofFetcher::signature(). */
    public static function signature(string $secretKey, string $nonce, string $host, string $publicKey): string
    {
        return hash_hmac('sha256', $nonce . '|' . $host . '|' . $publicKey, $secretKey);
    }

    /** The request host when the store claims it, else its first host: never a forged Host header. */
    private static function signedHost(StoreHosts $store, string $requestHost): string
    {
        $host = StoreHosts::normalizeHost($requestHost);
        $hosts = $store->hosts();

        return in_array($host, $hosts, true) ? $host : ($hosts[0] ?? '');
    }

    /**
     * @param array<string, int|string> $body
     *
     * @return array{status: int, body: string}
     */
    private static function json(int $status, array $body): array
    {
        return ['status' => $status, 'body' => (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }
}
