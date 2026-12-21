<?php

use App\Http\Controllers\Hr\GuideController;
use Illuminate\Support\Facades\Route;

// The guide to the People area: what each page is for and how to use it, for everyone on staff.
Route::get('/hr/guide', [GuideController::class, 'index'])->name('hr.guide.index');
