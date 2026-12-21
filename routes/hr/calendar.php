<?php

use App\Http\Controllers\Hr\TeamCalendarController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/calendar', TeamCalendarController::class)->name('hr.calendar.index');
