<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 8); // video | motion
            $table->string('title', 200);
            $table->foreignId('niche_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('motion_style_id')->nullable()->constrained()->nullOnDelete();
            $table->text('topic')->nullable();
            $table->string('language_code', 8)->default('id');
            $table->decimal('duration_minutes', 4, 1)->default(1.0);
            $table->json('chosen_angle')->nullable();
            $table->json('angles')->nullable();
            $table->foreignId('visual_style_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('voice_id')->nullable()->constrained()->nullOnDelete();
            $table->text('voice_style_note')->nullable();
            $table->string('aspect_ratio', 8)->default('16:9');
            $table->json('character_dna')->nullable();
            $table->unsignedBigInteger('character_ref_asset_id')->nullable();
            $table->json('seo')->nullable();
            $table->json('render_settings')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedSmallInteger('progress_pct')->default(0);
            $table->unsignedBigInteger('thumbnail_asset_id')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['user_id', 'type']);
            $table->index(['user_id', 'deleted_at']);
        });

        Schema::create('assets', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12); // image|audio|video|logo|ref|bgm|render
            $table->string('disk', 16);
            $table->text('path');
            $table->string('mime', 80);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('source', 24); // cloudflare|kie|upload|tts|external
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['project_id', 'kind']);
            $table->index(['user_id', 'deleted_at']);
        });

        Schema::create('motion_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('plan');
            $table->foreignId('audio_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->unsignedInteger('audio_duration_ms')->nullable();
            $table->json('auto_fix_log')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('generation_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('batch_id')->nullable()->index();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('target_type', 16)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('provider', 24);
            $table->string('model_slug', 60);
            $table->json('payload');
            $table->json('result')->nullable();
            $table->string('status', 12)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('idempotency_key', 80)->unique();
            $table->unsignedInteger('credit_cost')->default(0);
            $table->foreignId('credit_ledger_id')->nullable()->constrained('credit_ledger')->nullOnDelete();
            $table->string('error_code', 40)->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('api_key_id')->nullable()->constrained('user_api_keys')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('render_usage', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->date('rendered_on');
            $table->boolean('was_free');
            $table->foreignId('credit_ledger_id')->nullable()->constrained('credit_ledger')->nullOnDelete();
            $table->string('output_aspect', 8);
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'rendered_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('render_usage');
        Schema::dropIfExists('generation_jobs');
        Schema::dropIfExists('motion_plans');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('projects');
    }
};
