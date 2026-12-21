<?php

use App\Http\Controllers\Hr\MyStartController;
use Illuminate\Support\Facades\Route;

// "Getting started": what each person still owes their own record. Everyone on staff opens their own.
Route::get('/hr/welcome', [MyStartController::class, 'index'])->name('hr.welcome');
