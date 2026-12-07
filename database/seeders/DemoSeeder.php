<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CreditReason;
use App\Enums\ProjectStatus;
use App\Enums\ProjectType;
use App\Enums\UserRole;
use App\Models\CreditLedger;
use App\Models\CreditPackage;
use App\Models\Niche;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Shot;
use App\Models\TopupOrder;
use App\Models\User;
use App\Models\UserPreference;
use App\Models\VisualStyle;
use App\Models\Voice;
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
            ['Rina Wulandari', 'rina.wulandari@contoh.test', 4, 'Kejayaan Armada Laut Majapahit', 'sejarah-peradaban'],
            ['Dedi Kurniawan', 'dedi.kurniawan@contoh.test', 120, 'Misteri Hilangnya Kota Pompeii', 'misteri-investigasi'],
            ['Siti Nurhaliza Putri', 'siti.putri@contoh.test', 45, 'Kisah Sahabat Bilal bin Rabah', 'kisah-islami'],
            ['Budi Santoso', 'budi.santoso@contoh.test', 250, 'Kenapa Gaji Habis di Tengah Bulan', 'bisnis-keuangan'],
            ['Agus Prasetyo', 'agus.prasetyo@contoh.test', 18, 'Rahasia Bangkitnya Indomie ke Dunia', 'bisnis-keuangan'],
            ['Studio Nusantara Media', 'admin@nusantaramedia.test', 500, 'Makna Filosofi Hanacaraka', 'budaya-nusantara'],
        ];

        $starterPkg = CreditPackage::query()->where('slug', 'starter')->first();
        $defaultStyle = VisualStyle::query()->where('slug', 'sinematik-realistis')->first();
        $defaultVoice = Voice::query()->where('slug', 'bima')->first();

        foreach ($demoUsers as $idx => [$name, $email, $credits, $projectTitle, $nicheSlug]) {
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

            if ($user->projects()->count() === 0) {
                $niche = Niche::query()->where('slug', $nicheSlug)->first();
                $project = Project::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'type' => ProjectType::Video,
                    'title' => $projectTitle,
                    'niche_id' => $niche?->id,
                    'topic' => $projectTitle,
                    'language_code' => 'id',
                    'duration_minutes' => 5.0,
                    'visual_style_id' => $defaultStyle?->id,
                    'voice_id' => $defaultVoice?->id,
                    'aspect_ratio' => '16:9',
                    'status' => ProjectStatus::Scripted,
                    'progress_pct' => 25,
                ]);

                for ($s = 1; $s <= 8; $s++) {
                    $scene = Scene::query()->create([
                        'project_id' => $project->id,
                        'position' => $s,
                        'title' => "Babak {$s}: {$projectTitle}",
                        'narration' => "Narasi dokumenter babak {$s} membahas {$projectTitle} secara runtut dan menarik.",
                        'voice_status' => $s <= 2 ? 'ready' : 'empty',
                    ]);

                    for ($sh = 1; $sh <= 4; $sh++) {
                        Shot::query()->create([
                            'scene_id' => $scene->id,
                            'position' => $sh,
                            'title' => "Shot {$s}.{$sh}",
                            'image_prompt' => "Adegan sinematik {$projectTitle}, babak {$s} bagian {$sh}, pencahayaan dramatis.",
                            'image_status' => ($s === 1 && $sh <= 2) ? 'ready' : ($s === 2 && $sh === 1 ? 'failed' : 'empty'),
                        ]);
                    }
                }
            }

            if ($starterPkg !== null && TopupOrder::query()->where('user_id', $user->id)->count() === 0) {
                $statuses = ['paid', 'pending', 'expired'];
                TopupOrder::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'package_id' => $starterPkg->id,
                    'credits' => $starterPkg->credits,
                    'amount_idr' => $starterPkg->price_idr,
                    'status' => $statuses[$idx % count($statuses)],
                    'gateway' => 'midtrans',
                    'gateway_ref' => 'DEMO-'.strtoupper(Str::random(10)),
                    'expires_at' => now()->addDay(),
                ]);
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
