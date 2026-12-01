<?php

namespace App\Tests\Service;

use App\Service\DataCiteAuth;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class DataCiteAuthTest extends TestCase
{
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['APP_ENV', 'AUTH_CONFIG_DATACITE', 'DATACITE_USERNAME', 'DATACITE_PASSWORD'] as $name) {
            $this->environment[$name] = [
                'env' => $this->clearEnvironmentVariable($_ENV, $name),
                'server' => $this->clearEnvironmentVariable($_SERVER, $name),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $variables) {
            $this->restoreEnvironmentVariable($_ENV, $name, $variables['env']);
            $this->restoreEnvironmentVariable($_SERVER, $name, $variables['server']);
        }
    }

    private function clearEnvironmentVariable(array &$environment, string $name): array
    {
        $previous = [
            'exists' => array_key_exists($name, $environment),
            'value' => $environment[$name] ?? null,
        ];
        $environment[$name] = '';

        return $previous;
    }

    private function restoreEnvironmentVariable(array &$environment, string $name, array $previous): void
    {
        if ($previous['exists']) {
            $environment[$name] = $previous['value'];
        } else {
            unset($environment[$name]);
        }
    }

    public function testUsernameAndPasswordAreUsedInEveryEnvironment(): void
    {
        $_ENV['DATACITE_USERNAME'] = 'user';
        $_ENV['DATACITE_PASSWORD'] = 'pass:word';
        $_ENV['AUTH_CONFIG_DATACITE'] = 'ignored-user:ignored-password';

        foreach (['dev', 'test', 'prod', 'other'] as $environment) {
            $_ENV['APP_ENV'] = $environment;
            self::assertSame(['user', 'pass:word'], DataCiteAuth::getAuthConfig());
        }
    }

    public function testServerEnvironmentIsSupported(): void
    {
        unset($_ENV['DATACITE_USERNAME'], $_ENV['DATACITE_PASSWORD']);
        $_SERVER['DATACITE_USERNAME'] = 'user';
        $_SERVER['DATACITE_PASSWORD'] = 'password';

        self::assertSame(['user', 'password'], DataCiteAuth::getAuthConfig());
    }

    public function testHttpClientUsesUsernameAndPasswordForBasicAuth(): void
    {
        $_ENV['DATACITE_USERNAME'] = 'user';
        $_ENV['DATACITE_PASSWORD'] = 'pass:word';
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertContains('Authorization: Basic ' . base64_encode('user:pass:word'), $options['headers']);

            return new MockResponse();
        });

        $client->request('GET', 'https://example.org/', ['auth_basic' => DataCiteAuth::getAuthConfig()]);
    }

    public function testMissingCredentialsAreRejectedEvenWithAuthConfig(): void
    {
        $_ENV['AUTH_CONFIG_DATACITE'] = 'ignored-user:ignored-password';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Set DATACITE_USERNAME and DATACITE_PASSWORD.');

        DataCiteAuth::getAuthConfig();
    }

    public function testMissingPasswordIsRejected(): void
    {
        $_ENV['DATACITE_USERNAME'] = 'user';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Set DATACITE_USERNAME and DATACITE_PASSWORD.');

        DataCiteAuth::getAuthConfig();
    }

    public function testMissingUsernameIsRejected(): void
    {
        $_ENV['DATACITE_PASSWORD'] = 'password';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Set DATACITE_USERNAME and DATACITE_PASSWORD.');

        DataCiteAuth::getAuthConfig();
    }
}
