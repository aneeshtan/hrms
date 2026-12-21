<?php

use App\Http\Controllers\Hr\OfficeController;
use Illuminate\Support\Facades\Route;

// Live office: each company's or branch's floor plan, and today on it for HR and viewers. The JSON addresses have no
// file extension, so a web server that hands anything ending in one to its static file handler still passes them on.
Route::get('/hr/office', [OfficeController::class, 'index'])->name('hr.office.index');
Route::get('/hr/office/{company}/plan', [OfficeController::class, 'plan'])->name('hr.office.plan.show')->whereNumber('company');
Route::patch('/hr/office/{company}/plan', [OfficeController::class, 'savePlan'])->name('hr.office.plan.update')->whereNumber('company');
Route::get('/hr/office/{company}/today', [OfficeController::class, 'today'])->name('hr.office.today')->middleware('throttle:staff')->whereNumber('company');
