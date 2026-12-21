<?php

use App\Http\Controllers\Hr\ReportBuilderController;
use App\Http\Controllers\Hr\ReportDashboardController;
use App\Http\Controllers\Hr\ReportsController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/reports', [ReportsController::class, 'index'])->name('hr.reports.index');
Route::get('/hr/reports/figures/download/{format}', [ReportsController::class, 'figuresDownload'])->name('hr.reports.figures.download')->whereIn('format', ['xlsx', 'csv'])->middleware('throttle:downloads');
Route::get('/hr/reports/master', [ReportsController::class, 'master'])->name('hr.reports.master');
Route::get('/hr/reports/master/download', [ReportsController::class, 'masterDownload'])->name('hr.reports.master.download')->middleware('throttle:downloads');
Route::get('/hr/reports/upload', [ReportsController::class, 'upload'])->name('hr.reports.upload');
Route::get('/hr/reports/upload/template/{kind}', [ReportsController::class, 'template'])->name('hr.reports.upload.template')->whereIn('kind', ['joiners', 'changes', 'leavers']);
Route::post('/hr/reports/upload/check', [ReportsController::class, 'check'])->name('hr.reports.upload.check');
Route::post('/hr/reports/upload/apply', [ReportsController::class, 'apply'])->name('hr.reports.upload.apply');
Route::post('/hr/reports/schedules', [ReportsController::class, 'storeSchedule'])->name('hr.reports.schedules.store');
Route::delete('/hr/reports/schedules/{hrReportSchedule}', [ReportsController::class, 'destroySchedule'])->name('hr.reports.schedules.destroy')->whereNumber('hrReportSchedule');

// The dashboard and reports people build: every address is extension-free; downloads name the file in the response.
Route::get('/hr/reports/dashboard', ReportDashboardController::class)->name('hr.reports.dashboard');
Route::get('/hr/reports/custom', [ReportBuilderController::class, 'index'])->name('hr.reports.custom.index');
Route::get('/hr/reports/custom/new', [ReportBuilderController::class, 'create'])->name('hr.reports.custom.create');
Route::get('/hr/reports/custom/preview', [ReportBuilderController::class, 'preview'])->name('hr.reports.custom.preview');
Route::get('/hr/reports/custom/preview/download/{format}', [ReportBuilderController::class, 'previewDownload'])->name('hr.reports.custom.preview.download')->whereIn('format', ['xlsx', 'csv'])->middleware('throttle:downloads');
Route::post('/hr/reports/custom', [ReportBuilderController::class, 'store'])->name('hr.reports.custom.store');
Route::get('/hr/reports/custom/{hrSavedReport}', [ReportBuilderController::class, 'show'])->name('hr.reports.custom.show')->whereNumber('hrSavedReport');
Route::get('/hr/reports/custom/{hrSavedReport}/edit', [ReportBuilderController::class, 'edit'])->name('hr.reports.custom.edit')->whereNumber('hrSavedReport');
Route::put('/hr/reports/custom/{hrSavedReport}', [ReportBuilderController::class, 'update'])->name('hr.reports.custom.update')->whereNumber('hrSavedReport');
Route::delete('/hr/reports/custom/{hrSavedReport}', [ReportBuilderController::class, 'destroy'])->name('hr.reports.custom.destroy')->whereNumber('hrSavedReport');
Route::post('/hr/reports/custom/{hrSavedReport}/duplicate', [ReportBuilderController::class, 'duplicate'])->name('hr.reports.custom.duplicate')->whereNumber('hrSavedReport');
Route::post('/hr/reports/custom/{hrSavedReport}/pin', [ReportBuilderController::class, 'pin'])->name('hr.reports.custom.pin')->whereNumber('hrSavedReport');
Route::post('/hr/reports/custom/{hrSavedReport}/schedule', [ReportBuilderController::class, 'schedule'])->name('hr.reports.custom.schedule')->whereNumber('hrSavedReport');
Route::get('/hr/reports/custom/{hrSavedReport}/download/{format}', [ReportBuilderController::class, 'savedDownload'])->name('hr.reports.custom.download')->whereNumber('hrSavedReport')->whereIn('format', ['xlsx', 'csv'])->middleware('throttle:downloads');
Route::get('/hr/reports/files/{hrReportFile}', [ReportBuilderController::class, 'file'])->name('hr.reports.files.download')->whereNumber('hrReportFile')->middleware('throttle:downloads');
