<?php

use App\Http\Controllers\Hr\HrRequestController;
use Illuminate\Support\Facades\Route;

// HR requests: anyone on staff raises one; the people who handle its queue (HR or IT) reply, assign and resolve it.
Route::get('/hr/requests', [HrRequestController::class, 'index'])->name('hr.requests.index');
Route::post('/hr/requests', [HrRequestController::class, 'store'])->name('hr.requests.store');
Route::put('/hr/requests/categories', [HrRequestController::class, 'saveCategories'])->name('hr.requests.categories');
Route::get('/hr/requests/{hrRequest}', [HrRequestController::class, 'show'])->name('hr.requests.show')->whereNumber('hrRequest');
Route::post('/hr/requests/{hrRequest}/replies', [HrRequestController::class, 'reply'])->name('hr.requests.reply')->whereNumber('hrRequest');
Route::put('/hr/requests/{hrRequest}/status', [HrRequestController::class, 'status'])->name('hr.requests.status')->whereNumber('hrRequest');
Route::put('/hr/requests/{hrRequest}/assignee', [HrRequestController::class, 'assign'])->name('hr.requests.assign')->whereNumber('hrRequest');
Route::post('/hr/requests/{hrRequest}/reopen', [HrRequestController::class, 'reopen'])->name('hr.requests.reopen')->whereNumber('hrRequest');
