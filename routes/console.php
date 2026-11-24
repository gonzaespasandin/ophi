<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Datos públicos de ANMAT: el listado ALG cambia poco; los retiros, en el día.
Schedule::command('anmat:import --gluten-free')->weeklyOn(1, '04:00')->withoutOverlapping();
Schedule::command('anmat:import --recalls')->everyFourHours()->withoutOverlapping();
// Premium vence: renovaciones de Google Play (antes de vencer) y vencimientos del resto.
Schedule::command('subscriptions:sync')->hourly()->withoutOverlapping();
