<?php

namespace App\Exception;

use RuntimeException;

final class OaiException extends RuntimeException
{
    public function __construct(
        private readonly string $oaiCode,
        string $message,
        private readonly int $httpStatus = 400,
    ) {
        parent::__construct($message);
    }

    public function getOaiCode(): string
    {
        return $this->oaiCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
