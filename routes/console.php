<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('credits:reconcile')->dailyAt('00:05')->timezone((string) config('studio.timezone', 'Asia/Jakarta'));
Schedule::command('projects:purge-deleted')->dailyAt('02:00')->timezone((string) config('studio.timezone', 'Asia/Jakarta'));
Schedule::command('provider:balance')->everyFifteenMinutes();
Schedule::command('autopilot:tick')->everyFiveMinutes();
Schedule::command('drive:sync-archive')->dailyAt('03:00')->timezone((string) config('studio.timezone', 'Asia/Jakarta'));
Schedule::command('mugen:dispatch')->everyMinute()->withoutOverlapping(4);
Schedule::command('youtube:dispatch')->everyTwoMinutes()->withoutOverlapping(4);
