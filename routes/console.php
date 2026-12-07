<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('credits:reconcile')->dailyAt('00:05')->timezone((string) config('studio.timezone', 'Asia/Jakarta'));
