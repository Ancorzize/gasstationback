<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Limpieza programada diaria de tokens Sanctum expirados y sesiones viejas
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('auth:prune-tokens --keep=3')->dailyAt('03:30');
