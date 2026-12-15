<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('youtube_channels', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel_id', 64);
            $table->string('channel_title', 160);
            $table->string('channel_handle', 120)->nullable();
            $table->string('thumbnail_url', 500)->nullable();
            $table->string('google_email', 160)->nullable();
            $table->string('category_tag', 64)->default('umum');
            $table->text('refresh_token_encrypted');
            $table->text('access_token_encrypted')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('default_privacy', 20)->default('private');
            $table->string('default_category_id', 10)->default('22');
            $table->unsignedSmallInteger('daily_upload_limit')->default(5);
            $table->unsignedSmallInteger('min_gap_minutes')->default(180);
            $table->text('last_error')->nullable();
            $table->timestamp('last_uploaded_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'channel_id']);
            $table->index(['user_id', 'category_tag']);
        });

        Schema::table('content_schedules', function (Blueprint $table): void {
            $table->foreignId('youtube_channel_id')->nullable()->after('timezone')->constrained('youtube_channels')->nullOnDelete();
            $table->boolean('youtube_auto_publish')->default(false)->after('youtube_channel_id');
            $table->string('youtube_privacy', 20)->default('private')->after('youtube_auto_publish');
            $table->string('youtube_category_id', 10)->default('24')->after('youtube_privacy');
            $table->unsignedSmallInteger('youtube_jitter_minutes')->default(25)->after('youtube_category_id');
        });

        Schema::table('music_albums', function (Blueprint $table): void {
            $table->foreignId('youtube_channel_id')->nullable()->after('thumbnail_asset_id')->constrained('youtube_channels')->nullOnDelete();
        });

        Schema::create('youtube_publish_jobs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('youtube_channel_id')->constrained('youtube_channels')->cascadeOnDelete();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('video_asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignId('thumbnail_asset_id')->nullable()->constrained('assets')->nullOnDelete();
            $table->string('playlist_title', 150)->nullable();
            $table->string('title', 100);
            $table->text('description')->nullable();
            $table->json('tags')->nullable();
            $table->string('category_id', 10)->default('22');
            $table->string('default_language', 10)->default('id');
            $table->string('privacy_status', 20)->default('private');
            $table->timestamp('publish_at')->nullable();
            $table->timestamp('upload_trigger_at');
            $table->string('status', 24)->default('queued');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('youtube_video_id', 32)->nullable();
            $table->string('youtube_url', 255)->nullable();
            $table->string('effective_privacy', 24)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'upload_trigger_at']);
            $table->index(['user_id', 'status']);
            $table->index(['youtube_channel_id', 'publish_at']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('youtube_publish_jobs');

        Schema::table('music_albums', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('youtube_channel_id');
        });

        Schema::table('content_schedules', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('youtube_channel_id');
            $table->dropColumn([
                'youtube_auto_publish',
                'youtube_privacy',
                'youtube_category_id',
                'youtube_jitter_minutes',
            ]);
        });

        Schema::dropIfExists('youtube_channels');
    }
};
