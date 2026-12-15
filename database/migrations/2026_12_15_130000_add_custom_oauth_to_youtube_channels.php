<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_youtube_oauth_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('client_id', 255);
            $table->text('client_secret_encrypted');
            $table->string('label', 100)->nullable();
            $table->timestamps();
        });

        Schema::table('youtube_channels', function (Blueprint $table): void {
            $table->string('oauth_source', 20)->default('platform')->after('category_tag');
            $table->string('custom_client_id', 255)->nullable()->after('oauth_source');
            $table->text('custom_client_secret_encrypted')->nullable()->after('custom_client_id');
        });
    }

    public function down(): void
    {
        Schema::table('youtube_channels', function (Blueprint $table): void {
            $table->dropColumn([
                'oauth_source',
                'custom_client_id',
                'custom_client_secret_encrypted',
            ]);
        });

        Schema::dropIfExists('user_youtube_oauth_configs');
    }
};
