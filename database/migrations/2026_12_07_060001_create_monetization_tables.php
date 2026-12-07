<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('topup_orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->constrained('credit_packages')->restrictOnDelete();
            $table->unsignedInteger('credits');
            $table->unsignedInteger('amount_idr');
            $table->string('status', 12)->default('pending');
            $table->string('gateway', 16)->default('midtrans');
            $table->string('gateway_ref', 80)->nullable();
            $table->string('payment_method', 24)->nullable();
            $table->text('payment_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at');
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->unique(['gateway', 'gateway_ref']);
        });

        Schema::create('project_render_guarantee', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('credit_ledger_id')->constrained('credit_ledger')->restrictOnDelete();
            $table->timestamp('paid_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_render_guarantee');
        Schema::dropIfExists('topup_orders');
    }
};
