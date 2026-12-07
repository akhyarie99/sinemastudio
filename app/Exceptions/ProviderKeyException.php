<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

final class ProviderKeyException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'KEY_INVALID',
        public readonly bool $retryable = false,
        public readonly int $statusCode = 422,
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'retryable' => $this->retryable,
        ], $this->statusCode);
    }
}
