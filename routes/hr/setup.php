<?php

use App\Http\Controllers\Hr\SetupGuideController;
use Illuminate\Support\Facades\Route;

// The setup guide for HR and administrators. Everything here needs manage_hr.
Route::get('/hr/setup', [SetupGuideController::class, 'index'])->name('hr.setup.index');
Route::get('/hr/setup/staff-list', [SetupGuideController::class, 'staffList'])->name('hr.setup.staff-list')->middleware('throttle:downloads');
Route::post('/hr/setup/document-kinds', [SetupGuideController::class, 'storeDocumentKind'])->name('hr.setup.document-kinds.store');
Route::put('/hr/setup/document-kinds/{hrDocumentKind}', [SetupGuideController::class, 'updateDocumentKind'])->name('hr.setup.document-kinds.update')->whereNumber('hrDocumentKind');
Route::put('/hr/setup/sections', [SetupGuideController::class, 'saveSections'])->name('hr.setup.sections');
Route::get('/hr/setup/{step}/go', [SetupGuideController::class, 'go'])->name('hr.setup.go')->where('step', '[a-z]+');
Route::put('/hr/setup/{step}', [SetupGuideController::class, 'mark'])->name('hr.setup.mark')->where('step', '[a-z]+');
