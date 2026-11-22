<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\EventId;

/**
 * The deterministic event id of a purchase: UUID v5 of "<publicKey>:ga4_transaction:<order_id>" in
 * the GA4_DATALAYER_ORDER_NAMESPACE of the AxiTrace web SDK. The browser purchase on the success
 * page and the server purchase carry this same id, so AxiTrace keeps one of them.
 *
 * Parity with the web SDK and the AxiTrace server is pinned by tests/fixtures/ga4_uuid_parity_vector.txt.
 * Changing the namespace or the name format breaks the deduplication of every order.
 */
final class Ga4TransactionEventId
{
    /** web-sdk GA4_DATALAYER_ORDER_NAMESPACE. Fixed forever. */
    public const NAMESPACE = '7c1a1f2e-9d3b-5a44-8f21-6b0c5d4e3a27';

    private function __construct()
    {
    }

    public static function fromTransaction(string $publicKey, string $transactionId): string
    {
        return self::uuidV5(self::NAMESPACE, $publicKey . ':ga4_transaction:' . $transactionId);
    }

    /** RFC 4122 name-based UUID, version 5 (SHA-1); the name is hashed as its UTF-8 bytes. */
    public static function uuidV5(string $namespace, string $name): string
    {
        $hex = str_replace('-', '', $namespace);
        if (strlen($hex) !== 32 || !ctype_xdigit($hex)) {
            throw new \InvalidArgumentException(sprintf('Invalid UUID namespace "%s".', $namespace));
        }

        $hash = sha1((string) hex2bin($hex) . $name);
        $timeHi = ((int) hexdec(self::slice($hash, 12, 4)) & 0x0FFF) | 0x5000;
        $clockSeq = ((int) hexdec(self::slice($hash, 16, 4)) & 0x3FFF) | 0x8000;

        return sprintf(
            '%s-%s-%04x-%04x-%s',
            self::slice($hash, 0, 8),
            self::slice($hash, 8, 4),
            $timeHi,
            $clockSeq,
            self::slice($hash, 20, 12)
        );
    }

    /** A part of the 40-character SHA-1 hex digest (substr() returns false on PHP 7.4 when out of range). */
    private static function slice(string $hash, int $start, int $length): string
    {
        $part = substr($hash, $start, $length);
        if (!is_string($part) || strlen($part) !== $length) {
            throw new \LogicException('The SHA-1 digest is shorter than 40 characters.');
        }

        return $part;
    }
}
