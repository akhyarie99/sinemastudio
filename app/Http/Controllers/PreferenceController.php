<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserPreference;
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
}
