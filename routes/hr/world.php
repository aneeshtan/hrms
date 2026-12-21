<?php

use App\Http\Controllers\Hr\WorldMapController;
use Illuminate\Support\Facades\Route;

// The world map of the group's people, for HR of the whole group only (App\Hr\World\WorldMap). The JSON address has
// no file extension: the live server hands anything ending in one to the static file handler.
Route::get('/hr/world', [WorldMapController::class, 'index'])->name('hr.world.index');
Route::get('/hr/world/people', [WorldMapController::class, 'people'])->name('hr.world.people')->middleware('throttle:staff');
