<?php

use App\Http\Controllers\Hr\PolicyController;
use Illuminate\Support\Facades\Route;

// Policies and handbooks: everyone reads and signs their own; the library, reminders and campaign need manage_hr.
Route::get('/hr/policies', [PolicyController::class, 'index'])->name('hr.policies.index');
Route::post('/hr/policies', [PolicyController::class, 'store'])->name('hr.policies.store');
Route::post('/hr/policies/campaign', [PolicyController::class, 'campaign'])->name('hr.policies.campaign');
Route::put('/hr/policies/{policy}', [PolicyController::class, 'update'])->name('hr.policies.update')->whereNumber('policy');
Route::put('/hr/policies/{policy}/archive', [PolicyController::class, 'archive'])->name('hr.policies.archive')->whereNumber('policy');
Route::post('/hr/policies/{policy}/sign', [PolicyController::class, 'sign'])->name('hr.policies.sign')->whereNumber('policy');
Route::get('/hr/policies/{policy}/people', [PolicyController::class, 'people'])->name('hr.policies.people')->whereNumber('policy');
Route::post('/hr/policies/{policy}/remind', [PolicyController::class, 'remind'])->name('hr.policies.remind')->whereNumber('policy');
Route::get('/hr/policies/versions/{version}/open', [PolicyController::class, 'open'])->name('hr.policies.open')->whereNumber('version')->middleware('throttle:downloads');
Route::get('/hr/policies/versions/{version}/download', [PolicyController::class, 'download'])->name('hr.policies.download')->whereNumber('version')->middleware('throttle:downloads');
