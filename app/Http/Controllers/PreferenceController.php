<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserPreference;
use App\Services\Notification\RegistrationNotificationService;
use App\Services\WaResponderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PreferenceController extends Controller
{
    public function dismissAnnouncement(Request $request): JsonResponse
    {
        /** @var array{version: int} $validated */
        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $pref = UserPreference::query()->firstOrCreate(['user_id' => $user->id]);
        if ($validated['version'] > $pref->dismissed_announcement_version) {
            $pref->dismissed_announcement_version = $validated['version'];
            $pref->save();
        }

        return response()->json([
            'dismissed_announcement_version' => $pref->dismissed_announcement_version,
        ]);
    }

    public function updateLocale(Request $request): JsonResponse
    {
        /** @var array{locale: string} $validated */
        $validated = $request->validate([
            'locale' => ['required', Rule::in(['id', 'en'])],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['locale' => $validated['locale']])->save();

        return response()->json([
            'locale' => $user->locale,
        ]);
    }

    public function updatePhoneWa(
        Request $request,
        RegistrationNotificationService $notificationService,
    ): JsonResponse {
        /** @var array{phone_wa: string, name?: string|null} $validated */
        $validated = $request->validate([
            'phone_wa' => ['required', 'string', 'min:9', 'max:25'],
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
        ]);

        $normalized = WaResponderService::normalizePhoneNumber($validated['phone_wa']);
        if (strlen($normalized) < 10) {
            return response()->json([
                'message' => 'Format nomor WhatsApp tidak valid. Gunakan awalan 08 atau 628.',
            ], 422);
        }

        /** @var User $user */
        $user = $request->user();
        $wasEmpty = empty($user->phone_wa);
        $updates = ['phone_wa' => $normalized];
        if (! empty($validated['name'])) {
            $updates['name'] = trim($validated['name']);
        }
        $user->forceFill($updates)->save();

        if ($wasEmpty) {
            $notificationService->notifyPhoneRegistered($user);
        }

        return response()->json([
            'phone_wa' => $user->phone_wa,
            'name' => $user->name,
            'message' => 'Nomor WhatsApp berhasil disimpan.',
        ]);
    }
}
