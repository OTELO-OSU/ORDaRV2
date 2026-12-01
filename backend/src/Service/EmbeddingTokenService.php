<?php

namespace App\Service;

/**
 * Issues short-lived, scope-bound HMAC tokens used to authenticate this backend
 * to the embedding microservice (inter-service auth, no shared long-lived API key).
 *
 * Token format: "<scope>:<expiry_epoch>:<hex_hmac_sha256>".
 */
class EmbeddingTokenService
{
    private const DEFAULT_TTL_SECONDS = 60;

    public function __construct(
        private readonly string $hmacSecret,
    ) {
    }

    public function issue(string $scope, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): string
    {
        $expiry = time() + $ttlSeconds;
        $signature = hash_hmac('sha256', "{$scope}:{$expiry}", $this->hmacSecret);

        return "{$scope}:{$expiry}:{$signature}";
    }
}
