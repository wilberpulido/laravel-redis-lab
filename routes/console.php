<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Feeds the Horizon metrics charts; without snapshots the dashboard graphs stay empty.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
