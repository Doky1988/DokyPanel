<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('dokypanel:metrics')->everyFiveMinutes()->withoutOverlapping();
