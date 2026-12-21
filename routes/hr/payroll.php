<?php

use App\Http\Controllers\Hr\PayrollController;
use App\Http\Controllers\Hr\PayrollEngineController;
use App\Http\Controllers\Hr\PayslipController;
use Illuminate\Support\Facades\Route;

// Payroll support, for Manage HR only: monthly inputs for each company's external payroll provider (prepared by one
// person, checked by another, marked sent and locked), provisions for gratuity and leave with month-end snapshots, and
// the staff cost hand-off and budgets for Finance. Downloads have no file extension so they reach the application.
Route::get('/hr/payroll', [PayrollController::class, 'index'])->name('hr.payroll.index');
Route::post('/hr/payroll/runs', [PayrollController::class, 'store'])->name('hr.payroll.runs.store');
Route::get('/hr/payroll/runs/{run}', [PayrollController::class, 'show'])->name('hr.payroll.runs.show')->whereNumber('run');
Route::post('/hr/payroll/runs/{run}/assemble', [PayrollController::class, 'assemble'])->name('hr.payroll.runs.assemble')->whereNumber('run');
Route::post('/hr/payroll/runs/{run}/lines/{line}/one-offs', [PayrollController::class, 'storeOneOff'])->name('hr.payroll.one-offs.store')->whereNumber(['run', 'line']);
Route::delete('/hr/payroll/runs/{run}/lines/{line}/one-offs/{index}', [PayrollController::class, 'destroyOneOff'])->name('hr.payroll.one-offs.destroy')->whereNumber(['run', 'line', 'index']);
Route::post('/hr/payroll/runs/{run}/check', [PayrollController::class, 'check'])->name('hr.payroll.runs.check')->whereNumber('run');
Route::post('/hr/payroll/runs/{run}/sent', [PayrollController::class, 'sent'])->name('hr.payroll.runs.sent')->whereNumber('run');
Route::post('/hr/payroll/runs/{run}/lock', [PayrollController::class, 'lock'])->name('hr.payroll.runs.lock')->whereNumber('run');
Route::get('/hr/payroll/runs/{run}/export', [PayrollController::class, 'export'])->name('hr.payroll.runs.export')->whereNumber('run');
Route::get('/hr/payroll/provisions', [PayrollController::class, 'provisions'])->name('hr.payroll.provisions');
Route::post('/hr/payroll/provisions/snapshot', [PayrollController::class, 'snapshot'])->name('hr.payroll.provisions.snapshot');
Route::get('/hr/payroll/finance', [PayrollController::class, 'finance'])->name('hr.payroll.finance');
Route::get('/hr/payroll/finance/export', [PayrollController::class, 'financeExport'])->name('hr.payroll.finance.export');
Route::post('/hr/payroll/budgets', [PayrollController::class, 'storeBudget'])->name('hr.payroll.budgets.store');
Route::delete('/hr/payroll/budgets/{budget}', [PayrollController::class, 'destroyBudget'])->name('hr.payroll.budgets.destroy')->whereNumber('budget');

// The payroll engine, for a company whose payroll is worked out here: its pay components and settings, off-cycle runs,
// loans and salary advances, a person's pay structure, the bank files of an approved run, and payslips. Everyone may
// ask for a payslip; the controller shows a person only their own, and HR only within its pay access.
Route::get('/hr/payroll/components', [PayrollEngineController::class, 'components'])->name('hr.payroll.components');
Route::post('/hr/payroll/components', [PayrollEngineController::class, 'storeComponent'])->name('hr.payroll.components.store');
Route::put('/hr/payroll/components/{component}', [PayrollEngineController::class, 'updateComponent'])->name('hr.payroll.components.update')->whereNumber('component');
Route::put('/hr/payroll/companies/{company}/settings', [PayrollEngineController::class, 'saveSettings'])->name('hr.payroll.settings.update')->whereNumber('company');
Route::post('/hr/payroll/off-cycle', [PayrollEngineController::class, 'storeOffCycle'])->name('hr.payroll.off-cycle.store');
Route::get('/hr/payroll/loans', [PayrollEngineController::class, 'loans'])->name('hr.payroll.loans');
Route::post('/hr/payroll/loans', [PayrollEngineController::class, 'storeLoan'])->name('hr.payroll.loans.store');
Route::post('/hr/payroll/loans/{loan}/approve', [PayrollEngineController::class, 'approveLoan'])->name('hr.payroll.loans.approve')->whereNumber('loan');
Route::post('/hr/payroll/loans/{loan}/decline', [PayrollEngineController::class, 'declineLoan'])->name('hr.payroll.loans.decline')->whereNumber('loan');
Route::post('/hr/payroll/loans/{loan}/settle', [PayrollEngineController::class, 'settleLoan'])->name('hr.payroll.loans.settle')->whereNumber('loan');
Route::post('/hr/payroll/loans/{loan}/settle/confirm', [PayrollEngineController::class, 'confirmSettlement'])->name('hr.payroll.loans.settle.confirm')->whereNumber('loan');
Route::get('/hr/payroll/runs/{run}/bank/wps', [PayrollEngineController::class, 'wps'])->name('hr.payroll.runs.wps')->whereNumber('run');
Route::get('/hr/payroll/runs/{run}/bank/advice', [PayrollEngineController::class, 'advice'])->name('hr.payroll.runs.advice')->whereNumber('run');
Route::get('/hr/payroll/runs/{run}/journal', [PayrollEngineController::class, 'journal'])->name('hr.payroll.runs.journal')->whereNumber('run');
Route::post('/hr/people/{member}/pay-structure', [PayrollEngineController::class, 'storeStructure'])->name('hr.payroll.structures.store')->whereNumber('member');
Route::get('/hr/payslips/{line}', [PayslipController::class, 'show'])->name('hr.payslips.show')->whereNumber('line');
