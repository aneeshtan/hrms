<?php

use App\Http\Controllers\Hr\PeopleController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/people', [PeopleController::class, 'index'])->name('hr.people.index');
Route::get('/hr/people/export', [PeopleController::class, 'export'])->name('hr.people.export')->middleware('throttle:downloads');
Route::get('/hr/people/search', [PeopleController::class, 'search'])->name('hr.people.search');
