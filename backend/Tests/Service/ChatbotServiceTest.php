<?php

namespace App\Tests\Service;

use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;
use App\Service\ChatbotService;
use App\Service\EmbeddingTokenService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ChatbotServiceTest extends TestCase
{
    private HttpClientInterface&MockObject $httpClient;
    private ParameterBagInterface&MockObject $params;
    private EmbeddingTokenService&MockObject $embeddingTokenService;
    private LoggerInterface&MockObject $logger;

    private const CHATBOT_URL = 'https://chatbot.local/v1/chat';
    private const RAG_URL = 'https://rag.local';

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->params = $this->createMock(ParameterBagInterface::class);
        $this->embeddingTokenService = $this->createMock(EmbeddingTokenService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function makeService(int $topK = 4): ChatbotService
    {
        return new ChatbotService(
            $this->httpClient,
            self::CHATBOT_URL,
            self::RAG_URL,
            $this->params,
            $this->embeddingTokenService,
            $this->logger,
            $topK
        );
    }

    private function ragResponse(array $body, int $status = 200): ResponseInterface&MockObject
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getContent')->willReturn(json_encode($body));

        return $response;
    }

    public function testAskThrowsBadRequestExceptionWhenMessageIsBlank(): void
    {
        $this->httpClient->expects($this->never())->method('request');

        $this->expectException(BadRequestException::class);

        $this->makeService()->ask('   ');
    }

    public function testAskSendsContextFromRagAndReturnsChatbotAnswer(): void
    {
        $this->embeddingTokenService->method('issue')->with('search')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $ragResponse = $this->ragResponse([
            'results' => [
                ['text' => 'Chunk one.'],
                ['text' => 'Chunk two.'],
            ],
        ]);

        $chatResponse = $this->createMock(ResponseInterface::class);
        $chatResponse->method('getStatusCode')->willReturn(200);
        $chatResponse->method('getContent')->willReturn(json_encode([
            'choices' => [
                ['message' => ['content' => ' Final answer. ']],
            ],
        ]));

        $this->httpClient->expects($this->exactly(2))
            ->method('request')
            ->willReturnCallback(function (string $method, string $url, array $options) use ($ragResponse, $chatResponse) {
                if ($url === self::RAG_URL . '/search') {
                    $this->assertSame('Hello there', $options['json']['query']);
                    return $ragResponse;
                }
                if ($url === self::CHATBOT_URL) {
                    $this->assertStringContainsString('Chunk one.', $options['json']['messages'][0]['content']);
                    return $chatResponse;
                }
                $this->fail('Unexpected URL called: ' . $url);
            });

        $result = $this->makeService()->ask('Hello there');

        $this->assertSame('Final answer.', $result);
    }

    public function testAskStillAnswersWhenRagServiceIsUnreachable(): void
    {
        $this->embeddingTokenService->method('issue')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $chatResponse = $this->createMock(ResponseInterface::class);
        $chatResponse->method('getStatusCode')->willReturn(200);
        $chatResponse->method('getContent')->willReturn(json_encode([
            'choices' => [['message' => ['content' => 'Answer without context']]],
        ]));

        $exception = $this->createMock(TransportExceptionInterface::class);

        $this->httpClient->method('request')
            ->willReturnCallback(function (string $method, string $url) use ($exception, $chatResponse) {
                if ($url === self::RAG_URL . '/search') {
                    throw $exception;
                }
                return $chatResponse;
            });

        $result = $this->makeService()->ask('Question with no context');

        $this->assertSame('Answer without context', $result);
    }

    public function testAskLimitsHistoryToLastThreePairsAndFiltersInvalidEntries(): void
    {
        $this->embeddingTokenService->method('issue')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url, array $options) {
                if ($url === self::RAG_URL . '/search') {
                    return $this->ragResponse(['results' => []]);
                }

                // 8 raw history entries provided; 2 invalid ones should be dropped,
                // and only the last 6 valid-shaped entries kept (array_slice(-6) is
                // applied to the raw array before filtering).
                $messages = $options['json']['messages'];
                $this->assertLessThanOrEqual(6, count($messages));

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(200);
                $response->method('getContent')->willReturn(json_encode([
                    'choices' => [['message' => ['content' => 'ok']]],
                ]));
                return $response;
            }
        );

        $history = [
            ['role' => 'user', 'content' => 'msg1'],
            ['role' => 'assistant', 'content' => 'msg2'],
            ['role' => 'user', 'content' => 'msg3'],
            ['role' => 'assistant', 'content' => 'msg4'],
            'not-an-array',
            ['role' => 'bogus', 'content' => 'msg5'],
            ['role' => 'user', 'content' => '   '],
            ['role' => 'user', 'content' => 'msg6'],
        ];

        $result = $this->makeService()->ask('Question', $history);

        $this->assertSame('ok', $result);
    }

    public function testAskThrowsInternalErrorExceptionWhenChatbotReturnsErrorStatus(): void
    {
        $this->embeddingTokenService->method('issue')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url) {
                if ($url === self::RAG_URL . '/search') {
                    return $this->ragResponse(['results' => []]);
                }

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(500);
                $response->method('getContent')->willReturn(json_encode(['detail' => 'boom']));
                return $response;
            }
        );

        $this->logger->expects($this->once())->method('error');

        $this->expectException(InternalErrorException::class);

        $this->makeService()->ask('Question');
    }

    public function testAskThrowsInternalErrorExceptionOnNonJsonResponse(): void
    {
        $this->embeddingTokenService->method('issue')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url) {
                if ($url === self::RAG_URL . '/search') {
                    return $this->ragResponse(['results' => []]);
                }

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(200);
                $response->method('getContent')->willReturn('not json at all');
                return $response;
            }
        );

        $this->expectException(InternalErrorException::class);

        $this->makeService()->ask('Question');
    }

    public function testAskThrowsInternalErrorExceptionWhenContentMissing(): void
    {
        $this->embeddingTokenService->method('issue')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url) {
                if ($url === self::RAG_URL . '/search') {
                    return $this->ragResponse(['results' => []]);
                }

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(200);
                $response->method('getContent')->willReturn(json_encode(['choices' => []]));
                return $response;
            }
        );

        $this->expectException(InternalErrorException::class);

        $this->makeService()->ask('Question');
    }

    public function testAskThrowsInternalErrorExceptionWhenTransportFails(): void
    {
        $this->embeddingTokenService->method('issue')->willReturn('embed-token');
        $this->params->method('get')->willReturnMap([
            ['albertApiKey', null, 'api-key'],
            ['albertModelId', null, 'model-id'],
        ]);

        $exception = $this->createMock(TransportExceptionInterface::class);

        $this->httpClient->method('request')->willReturnCallback(
            function (string $method, string $url) use ($exception) {
                if ($url === self::RAG_URL . '/search') {
                    return $this->ragResponse(['results' => []]);
                }
                throw $exception;
            }
        );

        $this->expectException(InternalErrorException::class);

        $this->makeService()->ask('Question');
    }
}