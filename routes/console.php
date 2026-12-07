<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Phase 3.4: release placements of assignments whose end date has passed (idempotent; writes also do this per employee under the tenant lock).
Schedule::command('org:expire-assignments')->dailyAt('00:10')->withoutOverlapping();

// Phase 4.1.D: reminders for pending approvals, driven by each tenant's configured route. Notifications only.
Schedule::command('approvals:send-reminders')->hourly()->withoutOverlapping();

// Only explicitly initialized balance policies opt a tenant into entitlement processing.
Schedule::command('balances:process-due')->dailyAt('00:20')->withoutOverlapping();

Schedule::call(static fn () => DB::table('attendance_previews')->where('expires_at', '<=', now()->toIso8601String())->delete())
    ->name('attendance:purge-expired-previews')->hourly();
