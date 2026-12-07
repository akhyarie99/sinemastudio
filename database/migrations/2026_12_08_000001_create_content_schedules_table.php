<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('content_schedules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('status', 24)->default('active');
            $table->unsignedInteger('window_days')->default(7);
            $table->boolean('auto_render')->default(false);
            $table->boolean('use_credit_if_quota_empty')->default(false);
            $table->string('aspect_ratio', 12)->default('16:9');
            $table->string('language_code', 12)->default('id');
            $table->string('timezone', 48)->default('Asia/Jakarta');
            $table->timestamp('last_dispatched_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('content_schedule_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('schedule_id')->constrained('content_schedules')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position')->default(1);
            $table->timestamp('scheduled_for')->index();
            $table->string('project_type', 20)->default('video');
            $table->string('topic', 300);
            $table->string('tone', 120)->nullable();
            $table->decimal('duration_minutes', 4, 1)->default(1.0);
            $table->string('aspect_ratio', 12)->default('16:9');
            $table->string('language_code', 12)->default('id');
            $table->unsignedBigInteger('niche_id')->nullable();
            $table->unsignedBigInteger('visual_style_id')->nullable();
            $table->unsignedBigInteger('motion_style_id')->nullable();
            $table->unsignedBigInteger('voice_id')->nullable();
            $table->boolean('auto_render')->default(false);
            $table->boolean('use_credit_if_quota_empty')->default(false);
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('output_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('status', 28)->default('pending');
            $table->string('current_step', 120)->nullable();
            $table->json('qa_report')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['schedule_id', 'status', 'position']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_schedule_items');
        Schema::dropIfExists('content_schedules');
    }
};
