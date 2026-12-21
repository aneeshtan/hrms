<?php

use App\Http\Controllers\Hr\ExitController;
use Illuminate\Support\Facades\Route;

// Resignation & exit: a person resigns, the manager acknowledges, HR accepts; HR prepares terminations a second person
// approves, runs the final settlement and records the exit interview. The statement download has no file extension.
Route::get('/hr/exit', [ExitController::class, 'index'])->name('hr.exits.index');
Route::post('/hr/exit', [ExitController::class, 'store'])->name('hr.exits.store');
Route::post('/hr/exit/terminations', [ExitController::class, 'terminate'])->name('hr.exits.terminate');
Route::put('/hr/exit/settings/rules', [ExitController::class, 'saveRules'])->name('hr.exits.rules');
Route::put('/hr/exit/settings/notice', [ExitController::class, 'saveNotice'])->name('hr.exits.notice');
Route::put('/hr/exit/settings/auto-disable', [ExitController::class, 'saveAutoDisable'])->name('hr.exits.auto-disable');
Route::get('/hr/exit/{separation}', [ExitController::class, 'show'])->name('hr.exits.show')->whereNumber('separation');
Route::post('/hr/exit/{separation}/withdraw', [ExitController::class, 'withdraw'])->name('hr.exits.withdraw')->whereNumber('separation');
Route::post('/hr/exit/{separation}/acknowledge', [ExitController::class, 'acknowledge'])->name('hr.exits.acknowledge')->whereNumber('separation');
Route::put('/hr/exit/{separation}/accept', [ExitController::class, 'accept'])->name('hr.exits.accept')->whereNumber('separation');
Route::post('/hr/exit/{separation}/evidence', [ExitController::class, 'evidence'])->name('hr.exits.evidence')->whereNumber('separation');
Route::put('/hr/exit/{separation}/approve', [ExitController::class, 'approve'])->name('hr.exits.approve')->whereNumber('separation');
Route::post('/hr/exit/{separation}/cancel', [ExitController::class, 'cancel'])->name('hr.exits.cancel')->whereNumber('separation');
Route::post('/hr/exit/{separation}/checklist', [ExitController::class, 'checklist'])->name('hr.exits.checklist')->whereNumber('separation');
Route::put('/hr/exit/{separation}/interview', [ExitController::class, 'interview'])->name('hr.exits.interview')->whereNumber('separation');
Route::post('/hr/exit/{separation}/settlement', [ExitController::class, 'calculate'])->name('hr.exits.settlement.calculate')->whereNumber('separation');
Route::put('/hr/exit/{separation}/settlement', [ExitController::class, 'updateSettlement'])->name('hr.exits.settlement.update')->whereNumber('separation');
Route::post('/hr/exit/{separation}/settlement/finalise', [ExitController::class, 'finalise'])->name('hr.exits.settlement.finalise')->whereNumber('separation');
Route::get('/hr/exit/{separation}/settlement/download', [ExitController::class, 'download'])->name('hr.exits.settlement.download')->whereNumber('separation');
