<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('dokypanel:metrics')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('dokypanel:support-sync')->everyMinute()->withoutOverlapping();
