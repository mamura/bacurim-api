<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    foreach (config('financial.recurrence_runners', []) as $runner) {
        try {
            Artisan::call('financial:extend-recurrences', ['organization' => $runner['organization_public_id'], 'actor' => $runner['actor_public_id']]);
        } catch (Throwable $failure) {
            Log::warning('Recurrence maintenance failed', ['exception_type' => $failure::class]);
        }
    }
})->dailyAt('01:10')->name('financial-recurrence-horizon')->withoutOverlapping();
