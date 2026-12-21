<?php

use App\Http\Controllers\Hr\LeaveImportController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/leave-import', [LeaveImportController::class, 'index'])->name('hr.leave-import.index');
Route::get('/hr/leave-import/template', [LeaveImportController::class, 'template'])->name('hr.leave-import.template');
Route::post('/hr/leave-import/check', [LeaveImportController::class, 'check'])->name('hr.leave-import.check');
Route::post('/hr/leave-import/save', [LeaveImportController::class, 'save'])->name('hr.leave-import.save');
Route::delete('/hr/leave-import/{hrLeaveImport}', [LeaveImportController::class, 'undo'])->name('hr.leave-import.undo')->whereNumber('hrLeaveImport');
