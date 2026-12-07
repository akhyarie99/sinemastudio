<?php

declare(strict_types=1);

use App\Enums\CreditReason;
use App\Models\User;
use App\Services\Credits\CreditService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

it('prevents negative balance when two concurrent processes attempt to spend the same balance', function () {
    $tempDb = tempnam(sys_get_temp_dir(), 'sinema_conc_').'.sqlite';
    touch($tempDb);

    $originalDefault = config('database.default');
    $originalSqliteDb = config('database.connections.sqlite.database');

    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $tempDb,
    ]);
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    try {
        Artisan::call('migrate', ['--force' => true]);

        /** @var CreditService $service */
        $service = app(CreditService::class);
        $user = User::factory()->create(['credit_balance' => 0]);
        $service->adjust($user, 10, CreditReason::Topup, note: 'Saldo awal konkurensi');

        $workerScript = <<<'PHP'
<?php
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $argv[2],
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\DB::reconnect('sqlite');
Illuminate\Support\Facades\DB::statement('PRAGMA busy_timeout = 5000');

$user = App\Models\User::findOrFail((int) $argv[3]);
$service = app(App\Services\Credits\CreditService::class);

try {
    $service->charge($user, 6, App\Enums\CreditReason::ImagePro, idempotencyKey: 'conc-' . $argv[4]);
    echo "OK\n";
} catch (App\Exceptions\InsufficientCreditsException $e) {
    echo "INSUFFICIENT\n";
} catch (Throwable $e) {
    echo "ERR:" . $e->getMessage() . "\n";
}
PHP;

        $scriptPath = tempnam(sys_get_temp_dir(), 'sinema_worker_').'.php';
        file_put_contents($scriptPath, $workerScript);

        $root = base_path();
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $p1 = proc_open([PHP_BINARY, $scriptPath, $root, $tempDb, (string) $user->id, 'w1'], $descriptors, $pipes1);
        $p2 = proc_open([PHP_BINARY, $scriptPath, $root, $tempDb, (string) $user->id, 'w2'], $descriptors, $pipes2);

        $out1 = stream_get_contents($pipes1[1]);
        $out2 = stream_get_contents($pipes2[1]);
        fclose($pipes1[0]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[0]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        proc_close($p1);
        proc_close($p2);

        @unlink($scriptPath);

        $results = [trim((string) $out1), trim((string) $out2)];
        sort($results);

        expect($results)->toBe(['INSUFFICIENT', 'OK']);

        $user->refresh();
        expect($user->credit_balance)->toBe(4)
            ->and($service->reconcile()['mismatches'])->toBeEmpty();
    } finally {
        DB::disconnect('sqlite');
        config([
            'database.default' => $originalDefault,
            'database.connections.sqlite.database' => $originalSqliteDb,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        @unlink($tempDb);
    }
});
