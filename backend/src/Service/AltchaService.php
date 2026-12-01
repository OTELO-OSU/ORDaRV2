<?php

namespace App\Service;

use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\ChallengeOptions;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Wraps the self-hosted, open-source ALTCHA proof-of-work captcha (no third-party
 * service, no API keys, no tracking) used to slow down automated message spam.
 */
class AltchaService
{
    private const CHALLENGE_TTL_SECONDS = 600;

    private readonly Altcha $altcha;
    private readonly CacheItemPoolInterface $altchaCache;

    public function __construct(
    #[\SensitiveParameter] string $hmacKey,
        CacheItemPoolInterface $altchaCache
    ) {
        $this->altcha = new Altcha($hmacKey);
        $this->altchaCache = $altchaCache;
    }

    /**
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string}
     */
    public function createChallenge(): array
    {
        $challenge = $this->altcha->createChallenge(new ChallengeOptions(
            expires: (new \DateTimeImmutable())->add(new \DateInterval('PT' . self::CHALLENGE_TTL_SECONDS . 'S')),
        ));

        return [
            'algorithm' => $challenge->algorithm,
            'challenge' => $challenge->challenge,
            'maxnumber' => $challenge->maxNumber,
            'salt' => $challenge->salt,
            'signature' => $challenge->signature,
        ];
    }

    /**
     * @param mixed $payload The base64-encoded solution string submitted by the widget
     */
    public function verify(mixed $payload): bool
    {
        if (!is_string($payload) || $payload === '') return false;
        try {
            if (!$this->altcha->verifySolution($payload, true)) return false;

            // Check if the solution has already been used (to prevent replay attacks)
            $key  = 'altcha_used_' . hash('sha256', $payload);
            $item = $this->altchaCache->getItem($key);
            if ($item->isHit()) return false; // already used
            $item->set(true)->expiresAfter(self::CHALLENGE_TTL_SECONDS);
            $this->altchaCache->save($item);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
