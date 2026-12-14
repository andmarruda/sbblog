<?php

use App\Models\TrustedDevice;
use Illuminate\Support\Facades\Schedule;

Schedule::command('articles:publish-scheduled')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('snapshots:build')->dailyAt('03:00')->onOneServer();
Schedule::command('events:prune')->dailyAt('04:00')->onOneServer();
Schedule::command('events:dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('events:probe')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('media:process-pending')->everyTenMinutes()->withoutOverlapping()->onOneServer();
// Horizon's throughput and runtime charts (ADR 0003).
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
Schedule::command('model:prune', ['--model' => [TrustedDevice::class]])->dailyAt('04:30')->onOneServer();
