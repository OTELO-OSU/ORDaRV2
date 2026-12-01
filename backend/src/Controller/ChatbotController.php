<?php

namespace App\Controller;

use App\Service\ChatbotService;
use App\Service\RateLimitGuard;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;

/**
 * Handles chatbot requests at POST /api/chatbot with per-account and per-IP rate limits.
 * The JSON body contains a required `message` and optional `history` entries
 * shaped as `{role: user|assistant, content: string}`.
 */
class ChatbotController extends AbstractController
{
    private const MAX_MESSAGE_LENGTH = 2000;
    private const MAX_HISTORY_ENTRIES = 20;
    private const MAX_HISTORY_ENTRY_LENGTH = 2000;
    private const ALLOWED_ROLES = ['user', 'assistant'];

    public function __construct(
        private readonly ChatbotService $chatbotService,
        private readonly LoggerInterface $logger,
        private readonly RateLimitGuard $rateLimitGuard,
        private readonly RateLimiterFactory $chatbotAccountLimiter,
        private readonly RateLimiterFactory $chatbotIpLimiter,
    ) {
    }

    /**
     * Handles POST requests to the /api/chatbot endpoint.
    * Requests may be anonymous; authenticated requests are additionally limited by account.
     */
    #[Route('/api/chatbot', methods: ['POST'])]
    public function chat(Request $request): JsonResponse
    {
        // Expensive external LLM + RAG calls: quota by account (if authenticated) and by IP
        $accountKey = $this->getUser()?->getUserIdentifier() ?? ($request->getClientIp() ?? 'unknown');
        $this->rateLimitGuard->enforce($this->chatbotAccountLimiter, $accountKey, 'chatbot_account', 'chatbot', $request);
        $this->rateLimitGuard->enforce($this->chatbotIpLimiter, $request->getClientIp() ?? 'unknown', 'chatbot_ip', 'chatbot', $request);

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            $this->logger->error('Invalid request body for chatbot endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        $message = $payload['message'] ?? '';
        $history = $payload['history'] ?? [];

        // Validate message
        if (!is_string($message) || trim($message) === '') {
            $this->logger->error('Message is required for chatbot endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            $this->logger->error('Message is too long for chatbot endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }

        // Validate history shape strictly — never forward untrusted structures as-is
        if (!is_array($history) || count($history) > self::MAX_HISTORY_ENTRIES) {
            $this->logger->error('Invalid history for chatbot endpoint from IP: ' . $request->getClientIp());
            throw new BadRequestException();
        }
        $sanitizedHistory = [];
        try {
            foreach ($history as $entry) {
                if (
                    !is_array($entry)
                    || !isset($entry['role'], $entry['content'])
                    || !in_array($entry['role'], self::ALLOWED_ROLES, true)
                    || !is_string($entry['content'])
                ) {
                    $this->logger->error('Invalid history entry for chatbot endpoint from IP: ' . $request->getClientIp());
                    throw new BadRequestException();
                }
                if (mb_strlen($entry['content']) > self::MAX_HISTORY_ENTRY_LENGTH){
                    // If entry is too long, truncate it to the maximum allowed length
                    $entry['content'] = mb_substr($entry['content'], 0, self::MAX_HISTORY_ENTRY_LENGTH);
                }
                $sanitizedHistory[] = [
                    'role' => $entry['role'],
                    'content' => $entry['content'],
                ];
            }

            $reply = $this->chatbotService->ask($message, $sanitizedHistory);
            return new JsonResponse(['reply' => $reply]);
        } catch (\Throwable $e) {
            if ($e instanceof BadRequestException) {
                throw $e; // Already logged above
            }
            // Never leak internal exception details (upstream API errors, config, stack info) to the client
            $this->logger->error('Chatbot request failed', ['exception' => $e]);
            throw new InternalErrorException();
        }
    }
}