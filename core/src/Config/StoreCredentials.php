<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Config;

/**
 * The keys and endpoints of ONE store, resolved when they are needed (multistore): an order of
 * store 1 always uses store 1's public key, secret key and tracking domain, whatever the request
 * it is processed in (buyer, payment callback, admin, retry).
 */
final class StoreCredentials
{
    private ExtensionConfig $config;

    private SecretKeyVault $vault;

    private EndpointResolver $endpoints;

    public function __construct(ExtensionConfig $config, SecretKeyVault $vault, EndpointResolver $endpoints)
    {
        $this->config = $config;
        $this->vault = $vault;
        $this->endpoints = $endpoints;
    }

    public function publicKey(int $storeId): string
    {
        return $this->config->publicKey($storeId);
    }

    public function secretKey(int $storeId): SecretKeyResult
    {
        return $this->vault->decrypt($this->config->secretKeyCiphertext($storeId), $storeId);
    }

    /** The usable secret key, or '' (absent or undecryptable). */
    public function secretKeyValue(int $storeId): string
    {
        return (string) $this->secretKey($storeId)->key();
    }

    public function endpoints(int $storeId, bool $verifyDns = true): ResolvedEndpoints
    {
        return $this->endpoints->resolve($this->config->trackingDomain($storeId), $verifyDns);
    }
}
