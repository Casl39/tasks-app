<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Раз в минуту ищем задачи с прошедшим дедлайном и ставим их в очередь.
Schedule::command('tasks:mark-overdue')->everyMinute()->withoutOverlapping();
