<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Psr\Log\LoggerInterface;
use App\Exception\BadRequestException;
use App\Exception\InternalErrorException;

/**
 * Service for interacting with the chatbot container, using RAG for context.
 *
 * public functions:
 * - ask() : Send a message to the chatbot and receive a response
 *
 * private functions:
 * - retrieveContext() : Query the RAG service for relevant doc chunks
 */
class ChatbotService
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $chatbotUrl,
        private readonly string $ragUrl,
        private ParameterBagInterface $params,
        private readonly EmbeddingTokenService $embeddingTokenService,
        private readonly LoggerInterface $logger,
        private readonly int $topK = 4,
    ) {
    }

    /**
     * Ask the chatbot a question and get a response.
     *
     * @param string $message The message to send to the chatbot.
     * @param array $history An optional array of previous messages in the conversation.
     * @return string The chatbot's response.
     * @throws \RuntimeException
     */
    public function ask(string $message, array $history = []): string
    {
        $trimmed = trim($message);
        if ($trimmed === '') {
            $this->logger->error('ChatbotService: Message cannot be empty.');
            throw new BadRequestException();
        }

        $messages = [];

        // Retrieve relevant chunks for THIS question and build the system message
        $context = $this->retrieveContext($trimmed);
        if ($context !== '') {
            $messages[] = [
                'role' => 'system',
                'content' => "You are a factual assistant. Use ONLY the information in the Context section below to answer. "
                    . "Do not add information that isn't explicitly stated in the Context. unless there is no information in the Context, then you can answer based on your general knowledge. "
                    . "If the Context does not contain the answer, start your reply with: \"I don't have this information in my documentation, but here is a guess: \" "
                    . "Never use code in your answer."
                    . "Context:\n" . $context,
            ];
        }

        // Add conversation history
        $history = array_slice($history, -6); // Limit to last 3 user-assistant pairs (6 messages)
        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $role = $entry['role'] ?? null;
            $content = $entry['content'] ?? null;
            if (!is_string($role) || !in_array($role, ['user', 'assistant', 'system'], true)) {
                continue;
            }
            if (!is_string($content) || trim($content) === '') {
                continue;
            }
            $messages[] = [
                'role' => $role,
                'content' => trim($content),
            ];
        }

        try {
            $response = $this->httpClient->request('POST', $this->chatbotUrl, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->params->get("albertApiKey"),
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => $this->params->get("albertModelId"),
                    'messages' => $messages,
                ],
                'query' => [
                    'required' => 'false',
                ]
            ]);
            $statusCode = $response->getStatusCode();
            $rawContent = $response->getContent(false);
            if ($statusCode >= 400) {
                $errorMessage = 'Chatbot container returned an error status: ' . $statusCode;
                $decodedError = json_decode($rawContent, true);
                $detail = $decodedError['detail'] ?? $decodedError['error'] ?? null;
                if (is_string($detail) && trim($detail) !== '') {
                    $errorMessage .= ' - ' . trim($detail);
                }
                $this->logger->error($errorMessage);
                throw new InternalErrorException();
            }

            $data = json_decode($rawContent, true);
            if (!is_array($data)) {
                $this->logger->error('Chatbot container returned a non-JSON response: ' . $rawContent);
                throw new InternalErrorException();
            }
            $content = $data['choices'][0]['message']['content'] ?? null;
            if (!is_string($content) || trim($content) === '') {
                $this->logger->error('Chatbot container returned an invalid response format: ' . $rawContent);
                throw new InternalErrorException();
            }

            return trim($content);
        } catch (ExceptionInterface $e) {
            $this->logger->error('Error communicating with chatbot container: ' . $e->getMessage());
            throw new InternalErrorException();
        }
    }

    /**
     * Query the RAG service for the most relevant doc chunks for this question.
     *
     * @param string $question
     * @return string Concatenated context chunks, or '' if none found / service unreachable.
     */
    private function retrieveContext(string $question): string
    {
        try {
            $response = $this->httpClient->request('POST', $this->ragUrl . '/search', [
                'headers' => ['Authorization' => 'Bearer ' . $this->embeddingTokenService->issue('search')],
                'json' => [
                    'query' => $question,
                    'top_k' => $this->topK,
                ],
            ]);
            if ($response->getStatusCode() >= 400) {
                return 'I did not find the information in my documentation. But here is a guess: '; // fail open: chatbot still answers, just without context
            }

            $data = json_decode($response->getContent(false), true);
            $results = $data['results'] ?? [];
            if (!is_array($results) || count($results) === 0) {
                return 'I did not find the information in my documentation. But here is a guess: ';
            }

            $texts = array_map(
                static fn (array $r) => $r['text'] ?? '',
                $results
            );
            return trim(implode("\n\n---\n\n", array_filter($texts)));
        } catch (ExceptionInterface $e) {
            // RAG service down shouldn't break the whole chatbot — just answer without context
            return 'I did not find the information in my documentation. But here is a guess: ';
        }
    }
}