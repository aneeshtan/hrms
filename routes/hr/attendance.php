<?php

use App\Http\Controllers\Hr\AttendanceClockController;
use App\Http\Controllers\Hr\AttendanceController;
use App\Http\Controllers\Hr\AttendanceFileImportController;
use App\Http\Controllers\Hr\RosterController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/attendance', [AttendanceController::class, 'index'])->name('hr.attendance.index');
Route::post('/hr/attendance/imports', [AttendanceController::class, 'upload'])->name('hr.attendance.imports.store');
Route::put('/hr/attendance/scanner-ids', [AttendanceController::class, 'link'])->name('hr.attendance.links.store');
Route::put('/hr/people/{member}/scanner-id', [AttendanceController::class, 'linkOne'])->name('hr.attendance.scanner-id.update')->whereNumber('member');
Route::put('/hr/attendance/settings', [AttendanceController::class, 'saveSettings'])->name('hr.attendance.settings');
Route::put('/hr/attendance/start', [AttendanceController::class, 'saveStart'])->name('hr.attendance.start');
Route::get('/hr/attendance/month/download', [AttendanceController::class, 'download'])->name('hr.attendance.download')->middleware('throttle:downloads');
Route::post('/hr/attendance/explanations', [AttendanceController::class, 'explain'])->name('hr.attendance.explanations.store');
Route::put('/hr/attendance/explanations/{explanation}/decision', [AttendanceController::class, 'decideExplanation'])->name('hr.attendance.explanations.decide')->whereNumber('explanation');
Route::put('/hr/attendance/days/{day}/overtime', [AttendanceController::class, 'decideOvertime'])->name('hr.attendance.overtime.decide')->whereNumber('day');

Route::get('/hr/attendance/roster', [RosterController::class, 'index'])->name('hr.attendance.roster');
Route::put('/hr/attendance/roster/days', [RosterController::class, 'saveDays'])->name('hr.attendance.roster.days');
Route::post('/hr/attendance/roster/patterns', [RosterController::class, 'savePattern'])->name('hr.attendance.roster.patterns');
Route::post('/hr/attendance/roster/copy', [RosterController::class, 'copyWeek'])->name('hr.attendance.roster.copy');
Route::post('/hr/attendance/roster/publish', [RosterController::class, 'publish'])->name('hr.attendance.roster.publish');
Route::post('/hr/attendance/shifts', [RosterController::class, 'storeShift'])->name('hr.attendance.shifts.store');
Route::put('/hr/attendance/shifts/{shift}', [RosterController::class, 'updateShift'])->name('hr.attendance.shifts.update')->whereNumber('shift');

Route::post('/hr/attendance/clock', [AttendanceClockController::class, 'punch'])->name('hr.attendance.clock')->middleware('throttle:10,1');
Route::put('/hr/attendance/clock-sites/{company}', [AttendanceClockController::class, 'saveSite'])->name('hr.attendance.clock-sites.update')->whereNumber('company');
Route::put('/hr/people/{member}/clock-anywhere', [AttendanceClockController::class, 'setAnywhere'])->name('hr.attendance.clock-anywhere')->whereNumber('member');
Route::put('/hr/attendance/overtime-rates/{company}', [AttendanceClockController::class, 'saveRates'])->name('hr.attendance.overtime-rates')->whereNumber('company');

Route::get('/hr/attendance/file-import', [AttendanceFileImportController::class, 'show'])->name('hr.attendance.file-import');
Route::post('/hr/attendance/file-import/preview', [AttendanceFileImportController::class, 'preview'])->name('hr.attendance.file-import.preview');
Route::post('/hr/attendance/file-import', [AttendanceFileImportController::class, 'store'])->name('hr.attendance.file-import.store');
