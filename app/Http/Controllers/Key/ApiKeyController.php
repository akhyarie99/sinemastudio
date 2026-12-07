<?php

declare(strict_types=1);

namespace App\Http\Controllers\Key;

use App\Enums\ApiKeyProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Key\StoreApiKeyRequest;
use App\Http\Requests\Key\TestApiKeyRequest;
use App\Models\User;
use App\Models\UserApiKey;
use App\Services\Keys\ApiKeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ApiKeyController extends Controller
{
    public function __construct(
        private readonly ApiKeyService $apiKeyService,
    ) {
    }

    public function index(Request $request, string $provider): JsonResponse
    {
        $enum = $this->resolveProvider($provider);
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'provider' => $enum->value,
            'keys' => $this->apiKeyService->listForUser($user, $enum),
            'counts' => $this->apiKeyService->countsForUser($user),
        ]);
    }

    public function store(StoreApiKeyRequest $request, string $provider): JsonResponse
    {
        $enum = $this->resolveProvider($provider);
        /** @var User $user */
        $user = $request->user();
        /** @var array<string, string|null> $validated */
        $validated = $request->validated();

        $credentials = collect($validated)
            ->except('label')
            ->map(fn ($v): string => (string) ($v ?? ''))
            ->all();

        $key = $this->apiKeyService->store(
            user: $user,
            provider: $enum,
            credentials: $credentials,
            label: isset($validated['label']) ? (string) $validated['label'] : null,
        );

        return response()->json([
            'message' => 'API key berhasil diverifikasi dan disimpan.',
            'key' => $this->apiKeyService->toPublicArray($key),
            'counts' => $this->apiKeyService->countsForUser($user),
        ], 201);
    }

    public function test(TestApiKeyRequest $request, string $provider): JsonResponse
    {
        $enum = $this->resolveProvider($provider);
        /** @var User $user */
        $user = $request->user();
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        if (isset($validated['id']) || isset($validated['slot'])) {
            $query = UserApiKey::query()
                ->where('user_id', $user->id)
                ->where('provider', $enum);

            if (isset($validated['id'])) {
                $query->where('id', (int) $validated['id']);
            } else {
                $query->where('slot', (int) $validated['slot']);
            }

            /** @var UserApiKey $stored */
            $stored = $query->firstOrFail();
            Gate::authorize('test', $stored);

            $updated = $this->apiKeyService->testStoredKey($stored);

            return response()->json([
                'message' => 'Koneksi berhasil! API key berstatus VALID & Aktif.',
                'key' => $this->apiKeyService->toPublicArray($updated),
            ]);
        }

        $credentials = collect($validated)
            ->except(['slot', 'id'])
            ->map(fn ($v): string => (string) ($v ?? ''))
            ->all();

        $this->apiKeyService->testCredentials($enum, $credentials);

        return response()->json([
            'message' => 'Koneksi berhasil! API key siap digunakan.',
        ]);
    }

    public function destroy(Request $request, string $provider, UserApiKey $apiKey): JsonResponse
    {
        $enum = $this->resolveProvider($provider);
        /** @var User $user */
        $user = $request->user();

        if ($apiKey->provider !== $enum) {
            abort(404);
        }

        Gate::authorize('delete', $apiKey);

        $this->apiKeyService->delete($apiKey);

        return response()->json([
            'message' => 'API key berhasil dihapus.',
            'counts' => $this->apiKeyService->countsForUser($user),
        ]);
    }

    private function resolveProvider(string $provider): ApiKeyProvider
    {
        $enum = ApiKeyProvider::tryFrom($provider);

        if ($enum === null) {
            abort(404);
        }

        return $enum;
    }
}
