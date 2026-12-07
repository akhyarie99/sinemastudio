<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CreditReason;
use App\Enums\UserRole;
use App\Models\CreditLedger;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            return;
        }

        $demoUsers = [
            ['Rina Wulandari', 'rina.wulandari@contoh.test', 4],
            ['Dedi Kurniawan', 'dedi.kurniawan@contoh.test', 120],
            ['Siti Nurhaliza Putri', 'siti.putri@contoh.test', 45],
            ['Budi Santoso', 'budi.santoso@contoh.test', 250],
            ['Agus Prasetyo', 'agus.prasetyo@contoh.test', 18],
            ['Studio Nusantara Media', 'admin@nusantaramedia.test', 500],
        ];

        foreach ($demoUsers as [$name, $email, $credits]) {
            $user = User::query()->firstOrCreate(
                ['email' => $email],
                [
                    'uuid' => (string) Str::uuid(),
                    'google_id' => 'demo-'.Str::slug($email),
                    'name' => $name,
                    'role' => UserRole::User,
                    'credit_balance' => $credits,
                    'locale' => 'id',
                    'email_verified_at' => now(),
                ]
            );

            UserPreference::query()->firstOrCreate(['user_id' => $user->id]);

            if ($user->creditLedger()->count() === 0) {
                $signupCredits = (int) config('studio.credits.signup', 4);
                CreditLedger::query()->create([
                    'user_id' => $user->id,
                    'delta' => $signupCredits,
                    'balance_after' => $signupCredits,
                    'reason' => CreditReason::Signup,
                    'note' => 'Bonus pendaftaran awal (Demo)',
                ]);

                if ($credits > $signupCredits) {
                    CreditLedger::query()->create([
                        'user_id' => $user->id,
                        'delta' => $credits - $signupCredits,
                        'balance_after' => $credits,
                        'reason' => CreditReason::AdminAdjust,
                        'note' => 'Saldo awal akun demo lokal',
                    ]);
                }
            }
        }

        $admin = User::query()->firstOrCreate(
            ['email' => 'admin@sinemastudio.test'],
            [
                'uuid' => (string) Str::uuid(),
                'google_id' => 'demo-admin-sinema',
                'name' => 'Admin Sinema',
                'role' => UserRole::Admin,
                'credit_balance' => 1000,
                'locale' => 'id',
                'email_verified_at' => now(),
            ]
        );

        UserPreference::query()->firstOrCreate(['user_id' => $admin->id]);

        if ($admin->creditLedger()->count() === 0) {
            CreditLedger::query()->create([
                'user_id' => $admin->id,
                'delta' => 1000,
                'balance_after' => 1000,
                'reason' => CreditReason::AdminAdjust,
                'note' => 'Saldo admin demo lokal',
            ]);
        }
    }
}
