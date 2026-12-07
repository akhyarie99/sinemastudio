<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('uuid')->nullable()->unique()->after('id');
            $table->string('google_id')->nullable()->unique()->after('uuid');
            $table->text('avatar_url')->nullable()->after('email');
            $table->string('role', 16)->default('user')->after('avatar_url');
            $table->integer('credit_balance')->default(0)->after('role');
            $table->boolean('is_banned')->default(false)->after('credit_balance');
            $table->text('banned_reason')->nullable()->after('is_banned');
            $table->string('locale', 5)->default('id')->after('banned_reason');
            $table->timestamp('last_login_at')->nullable()->after('locale');
            $table->string('last_seen_ip', 45)->nullable()->after('last_login_at');
            $table->unsignedBigInteger('storage_used_bytes')->default(0)->after('last_seen_ip');
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['uuid']);
            $table->dropUnique(['google_id']);
            $table->dropColumn([
                'uuid',
                'google_id',
                'avatar_url',
                'role',
                'credit_balance',
                'is_banned',
                'banned_reason',
                'locale',
                'last_login_at',
                'last_seen_ip',
                'storage_used_bytes',
            ]);
            $table->string('password')->nullable(false)->change();
        });
    }
};
