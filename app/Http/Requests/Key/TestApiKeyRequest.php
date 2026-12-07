<?php

declare(strict_types=1);

namespace App\Http\Requests\Key;

use Illuminate\Foundation\Http\FormRequest;

final class TestApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'slot' => ['nullable', 'integer', 'min:1', 'max:10'],
            'id' => ['nullable', 'integer'],
            'api_key' => ['nullable', 'string', 'max:255'],
            'account_id' => ['nullable', 'string', 'max:120'],
            'api_token' => ['nullable', 'string', 'max:255'],
            'worker_url' => ['nullable', 'url', 'max:255'],
            'worker_secret' => ['nullable', 'string', 'max:255'],
        ];
    }
}
