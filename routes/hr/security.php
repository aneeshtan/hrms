<?php

use App\Http\Controllers\Edition\SecurityController;
use Illuminate\Support\Facades\Route;

// The Security and data page (SecurityController): the controls of this install, its audit log and the
// controls summary for a client's reviewer. Administrators and HR for the whole group only.
// Downloads use addresses without a file extension.
Route::prefix('/hr/security')->name('hr.security.')->group(function (): void {
    Route::get('/', [SecurityController::class, 'index'])->name('index');
    Route::get('/audit', [SecurityController::class, 'audit'])->name('audit');
    Route::get('/audit/export', [SecurityController::class, 'exportAudit'])->middleware('throttle:downloads')->name('audit.export');
    Route::get('/summary', [SecurityController::class, 'summary'])->name('summary');
    Route::get('/summary/download', [SecurityController::class, 'downloadSummary'])->middleware('throttle:downloads')->name('summary.download');
    Route::post('/person-data', [SecurityController::class, 'exportPerson'])->middleware('throttle:downloads')->name('person-data');
});
