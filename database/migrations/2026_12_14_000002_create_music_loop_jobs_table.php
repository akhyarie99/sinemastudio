<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('music_loop_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('source_mode', 24)->default('compose'); // compose | extend_video
            $table->string('status', 24)->default('queued'); // queued | processing | completed | failed
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('stage_message', 255)->nullable();
            $table->unsignedInteger('target_duration_minutes')->default(60);
            $table->string('render_profile', 32)->default('compact_720p'); // compact_720p | sharp_1080p | stream_copy_raw
            $table->json('config')->nullable();
            $table->foreignId('output_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->unsignedBigInteger('output_size_bytes')->nullable();
            $table->unsignedInteger('output_duration_seconds')->nullable();
            $table->string('drive_file_id', 190)->nullable();
            $table->string('drive_web_url', 512)->nullable();
            $table->timestamp('auto_purged_from_vps_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('music_loop_jobs');
    }
};
