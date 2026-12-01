<?php

namespace App\Tests\Controller;

use App\Controller\CaptchaController;
use App\Service\AltchaService;
use PHPUnit\Framework\TestCase;

class CaptchaControllerTest extends TestCase
{
    public function testChallengeReturnsAltchaPayload(): void
    {
        $service = $this->createMock(AltchaService::class);
        $service->expects(self::once())->method('createChallenge')->willReturn([
            'algorithm' => 'SHA-256',
            'challenge' => 'challenge',
            'maxnumber' => 100,
            'salt' => 'salt',
            'signature' => 'signature',
        ]);

        $response = (new CaptchaController($service))->challenge();

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString(
            '{"algorithm":"SHA-256","challenge":"challenge","maxnumber":100,"salt":"salt","signature":"signature"}',
            $response->getContent(),
        );
    }
}
