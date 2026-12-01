<?php

namespace App\Controller;

use App\Service\AltchaService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Provides self-hosted ALTCHA proof-of-work challenges.
 * GET /api/captcha/challenge returns a challenge payload; no request body is needed.
 */
class CaptchaController extends AbstractController
{
    public function __construct(
        private readonly AltchaService $altchaService,
    ) {
    }

    #[Route('/api/captcha/challenge', methods: ['GET'])]
    public function challenge(): JsonResponse
    {
        return new JsonResponse($this->altchaService->createChallenge());
    }
}
