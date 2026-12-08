<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('user_drive_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('drive_email', 160)->nullable();
            $table->string('folder_id', 128)->nullable();
            $table->text('refresh_token_encrypted');
            $table->text('access_token_encrypted')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('auto_backup')->default(true);
            $table->unsignedSmallInteger('retention_days')->default(60);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::table('assets', function (Blueprint $table): void {
            $table->string('drive_file_id', 160)->nullable()->index()->after('meta');
            $table->string('drive_web_url', 500)->nullable()->after('drive_file_id');
            $table->timestamp('backed_up_at')->nullable()->after('drive_web_url');
            $table->timestamp('purged_from_vps_at')->nullable()->index()->after('backed_up_at');
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table): void {
            $table->dropColumn(['drive_file_id', 'drive_web_url', 'backed_up_at', 'purged_from_vps_at']);
        });

        Schema::dropIfExists('user_drive_connections');
    }
};
