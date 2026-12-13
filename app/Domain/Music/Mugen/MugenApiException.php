<?php

declare(strict_types=1);

namespace App\Domain\Music\Mugen;

use RuntimeException;

class MugenApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly bool $retryable = false,
        public readonly bool $pauseDispatcher = false,
        public readonly bool $criticalAuthError = false,
        public readonly bool $quotaExhausted = false,
    ) {
        parent::__construct($message, $statusCode);
    }
}
