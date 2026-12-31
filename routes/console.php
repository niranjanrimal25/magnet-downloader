<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keep progress/speeds/file lists fresh in the database even when
// nobody has a page open. Run `php artisan schedule:run` every minute
// (or `php artisan schedule:work` locally) to enable this.
Schedule::command('magnet:sync')
    ->everyMinute()
    ->withoutOverlapping();
