<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Central enforcement point for the application-level quotas defined in
 * config/packages/rate_limiter.yaml: consumes tokens, logs violations, and
 * responds with 429 + Retry-After (progressive backoff comes from the
 * sliding-window policies themselves — the wait grows as the window fills).
 */
class RateLimitGuard
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Consumes one token from the given limiter for $key; throws 429 if exhausted.
     */
    public function enforce(RateLimiterFactory $factory, string $key, string $limiterName, string $context, ?Request $request = null): void
    {
        $limit = $factory->create($key)->consume();
        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            $this->logger->warning('Rate limit exceeded', [
                'limiter' => $limiterName,
                'context' => $context,
                'route' => $request?->attributes->get('_route'),
                'ip' => $request?->getClientIp(),
            ]);
            throw new TooManyRequestsHttpException($retryAfter, 'Too many requests. Please try again later.');
        }
    }
}
