<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

fwrite(STDERR, "APP_ENV server=" . ($_SERVER['APP_ENV'] ?? 'UNSET') . " env=" . ($_ENV['APP_ENV'] ?? 'UNSET') . " getenv=" . (getenv('APP_ENV') ?: 'UNSET') . "\n");