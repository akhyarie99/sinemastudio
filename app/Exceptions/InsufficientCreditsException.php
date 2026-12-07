<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

final class InsufficientCreditsException extends RuntimeException
{
    public function __construct(
        public readonly int $required,
        public readonly int $available,
        string $message = 'Saldo kredit Anda tidak mencukupi untuk operasi ini.',
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'INSUFFICIENT_CREDITS',
            'retryable' => false,
            'required' => $this->required,
            'available' => $this->available,
        ], 402);
    }
}
