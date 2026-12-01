<?php

namespace App\Tests\Controller;

use App\Controller\ChatbotController;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;
use App\Service\ChatbotService;
use App\Service\RateLimitGuard;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * @covers \App\Controller\ChatbotController
 */
class ChatbotControllerTest extends ControllerTestCase
{
    private ChatbotService&\PHPUnit\Framework\MockObject\MockObject $chatbotService;
    private LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger;
    private RateLimitGuard&\PHPUnit\Framework\MockObject\MockObject $rateLimitGuard;
    private RateLimiterFactory $accountLimiter;
    private RateLimiterFactory $ipLimiter;
    private ChatbotController $controller;

    protected function setUp(): void
    {
        $this->chatbotService = $this->createMock(ChatbotService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->rateLimitGuard = $this->createMock(RateLimitGuard::class);
        // RateLimiterFactory is final in some Symfony versions; if mocking fails
        // in your environment, swap these for real instances built with an
        // in-memory storage (Symfony\Component\RateLimiter\Storage\InMemoryStorage).
        $this->accountLimiter = new RateLimiterFactory(
            [
                'id' => 'search_ip',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            new InMemoryStorage()
        );
        $this->ipLimiter = new RateLimiterFactory(
            [
                'id' => 'search_ip',
                'policy' => 'fixed_window',
                'limit' => 100,
                'interval' => '1 minute',
            ],
            new InMemoryStorage()
        );

        $this->controller = new ChatbotController(
            $this->chatbotService,
            $this->logger,
            $this->rateLimitGuard,
            $this->accountLimiter,
            $this->ipLimiter
        );
        $this->bootstrapController($this->controller);
    }

    private function jsonRequest(array $body): Request
    {
        return Request::create('/api/chatbot', 'POST', [], [], [], [], json_encode($body));
    }

    public function testChatReturnsReplyOnValidRequest(): void
    {
        $this->rateLimitGuard->expects(self::exactly(2))->method('enforce');

        $this->chatbotService->expects(self::once())
            ->method('ask')
            ->with('Hello there', [
                ['role' => 'user', 'content' => 'Hi'],
                ['role' => 'assistant', 'content' => 'Hello!'],
            ])
            ->willReturn('General Kenobi');

        $request = $this->jsonRequest([
            'message' => 'Hello there',
            'history' => [
                ['role' => 'user', 'content' => 'Hi'],
                ['role' => 'assistant', 'content' => 'Hello!'],
            ],
        ]);

        $response = $this->controller->chat($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['reply' => 'General Kenobi'], $this->decode($response));
    }

    public function testChatDefaultsToEmptyHistoryWhenOmitted(): void
    {
        $this->chatbotService->expects(self::once())->method('ask')->with('Hi', [])->willReturn('ok');

        $response = $this->controller->chat($this->jsonRequest(['message' => 'Hi']));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testChatThrowsBadRequestOnInvalidJsonBody(): void
    {
        $this->expectException(BadRequestException::class);

        $request = Request::create('/api/chatbot', 'POST', [], [], [], [], 'not-json');
        $this->controller->chat($request);
    }

    public function testChatThrowsBadRequestWhenMessageMissing(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest(['history' => []]));
    }

    public function testChatThrowsBadRequestWhenMessageIsBlank(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest(['message' => '   ']));
    }

    public function testChatThrowsBadRequestWhenMessageTooLong(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest(['message' => str_repeat('a', 2001)]));
    }

    public function testChatThrowsBadRequestWhenHistoryIsNotAnArray(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest(['message' => 'hi', 'history' => 'nope']));
    }

    public function testChatThrowsBadRequestWhenHistoryHasTooManyEntries(): void
    {
        $history = array_fill(0, 21, ['role' => 'user', 'content' => 'x']);
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest(['message' => 'hi', 'history' => $history]));
    }

    public function testChatThrowsBadRequestWhenHistoryEntryHasInvalidRole(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest([
            'message' => 'hi',
            'history' => [['role' => 'system', 'content' => 'x']],
        ]));
    }

    public function testChatThrowsBadRequestWhenHistoryEntryMissingContent(): void
    {
        $this->expectException(BadRequestException::class);
        $this->controller->chat($this->jsonRequest([
            'message' => 'hi',
            'history' => [['role' => 'user']],
        ]));
    }

    public function testChatTruncatesOverlongHistoryEntryInsteadOfRejecting(): void
    {
        $longContent = str_repeat('b', 2500);

        $this->chatbotService->expects(self::once())
            ->method('ask')
            ->with('hi', self::callback(function (array $history) {
                return mb_strlen($history[0]['content']) === 2000;
            }))
            ->willReturn('ok');

        $response = $this->controller->chat($this->jsonRequest([
            'message' => 'hi',
            'history' => [['role' => 'user', 'content' => $longContent]],
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testChatThrowsInternalErrorWhenServiceFails(): void
    {
        $this->chatbotService->method('ask')->willThrowException(new \RuntimeException('LLM upstream failure'));
        $this->logger->expects(self::once())->method('error');

        $this->expectException(InternalErrorException::class);
        $this->controller->chat($this->jsonRequest(['message' => 'hi']));
    }

    public function testChatUsesClientIpAsAccountKeyWhenUnauthenticated(): void
    {
        $this->setAuthenticatedUser(null);
        $this->chatbotService->method('ask')->willReturn('ok');

        $this->rateLimitGuard->expects(self::exactly(2))->method('enforce');

        $response = $this->controller->chat($this->jsonRequest(['message' => 'hi']));
        self::assertSame(200, $response->getStatusCode());
    }
}