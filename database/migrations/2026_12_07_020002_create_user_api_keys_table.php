<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('user_api_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 24);
            $table->unsignedSmallInteger('slot');
            $table->string('label', 60)->nullable();
            $table->text('secret_encrypted');
            $table->string('secret_hint', 24);
            $table->string('status', 16)->default('valid');
            $table->timestamp('cooldown_until')->nullable();
            $table->unsignedInteger('fail_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'provider', 'slot']);
            $table->index(['user_id', 'provider', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_api_keys');
    }
};
