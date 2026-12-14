<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            Schema::table('topup_orders', function (Blueprint $table): void {
                $table->dropForeign(['package_id']);
            });
        }

        Schema::table('topup_orders', function (Blueprint $table) use ($driver): void {
            $table->unsignedBigInteger('package_id')->nullable()->change();
            $table->string('note', 255)->nullable()->after('payment_url');
            $table->foreignId('created_by')->nullable()->after('note')->constrained('users')->nullOnDelete();

            if ($driver === 'mysql') {
                $table->foreign('package_id')->references('id')->on('credit_packages')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        Schema::table('topup_orders', function (Blueprint $table) use ($driver): void {
            if ($driver === 'mysql') {
                $table->dropForeign(['package_id']);
                $table->dropForeign(['created_by']);
            }
            $table->dropColumn(['note', 'created_by']);
        });
    }
};
