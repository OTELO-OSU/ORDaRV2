<?php

namespace App\Service;

use RuntimeException;

final class DataCiteAuth
{
    /** @return array{string, string} */
    public static function getAuthConfig(): array
    {
        $username = self::getEnvironmentVariable('DATACITE_USERNAME');
        $password = self::getEnvironmentVariable('DATACITE_PASSWORD');

        if ($username === null || $username === '' || $password === null || $password === '') {
            throw new RuntimeException('DataCite authentication is not configured. Set DATACITE_USERNAME and DATACITE_PASSWORD.');
        }

        return [$username, $password];
    }

    private static function getEnvironmentVariable(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }
}
