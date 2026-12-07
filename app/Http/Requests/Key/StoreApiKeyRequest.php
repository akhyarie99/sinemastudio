<?php

declare(strict_types=1);

namespace App\Http\Requests\Key;

use Illuminate\Foundation\Http\FormRequest;

final class StoreApiKeyRequest extends FormRequest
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
        $provider = (string) $this->route('provider');

        if ($provider === 'cloudflare') {
            return [
                'label' => ['nullable', 'string', 'max:60'],
                'account_id' => ['required_without:worker_url', 'nullable', 'string', 'max:120'],
                'api_token' => ['required_without:worker_url', 'nullable', 'string', 'max:255'],
                'worker_url' => ['nullable', 'url', 'max:255'],
                'worker_secret' => ['nullable', 'string', 'max:255'],
            ];
        }

        return [
            'label' => ['nullable', 'string', 'max:60'],
            'api_key' => ['required', 'string', 'min:10', 'max:255'],
        ];
    }
}
