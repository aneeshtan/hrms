<?php

use App\Http\Controllers\Hr\MovementController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/movements', [MovementController::class, 'index'])->name('hr.movements.index');
Route::post('/hr/movements', [MovementController::class, 'store'])->name('hr.movements.store');
Route::put('/hr/movements/{employeeMovement}/decision', [MovementController::class, 'decide'])->name('hr.movements.decide')->whereNumber('employeeMovement');

Route::post('/hr/custom-fields', [MovementController::class, 'storeField'])->name('hr.custom-fields.store');
Route::put('/hr/custom-fields/{hrCustomField}', [MovementController::class, 'updateField'])->name('hr.custom-fields.update')->whereNumber('hrCustomField');
Route::put('/hr/people/{member}/custom-values', [MovementController::class, 'saveValues'])->name('hr.people.custom-values')->whereNumber('member');

Route::post('/hr/people/{member}/change-requests', [MovementController::class, 'storeChangeRequest'])->name('hr.people.change-requests.store')->whereNumber('member');
Route::put('/hr/change-requests/{employeeChangeRequest}/decision', [MovementController::class, 'decideChangeRequest'])->name('hr.change-requests.decide')->whereNumber('employeeChangeRequest');
