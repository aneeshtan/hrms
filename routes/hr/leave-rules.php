<?php

use App\Http\Controllers\Hr\LeaveEncashmentController;
use App\Http\Controllers\Hr\LeaveRulesController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/leave-rules', [LeaveRulesController::class, 'index'])->name('hr.leave-rules.index');
Route::post('/hr/leave-rules/types', [LeaveRulesController::class, 'storeType'])->name('hr.leave-rules.types.store');
Route::put('/hr/leave-rules/types/{hrLeaveType}', [LeaveRulesController::class, 'updateType'])->name('hr.leave-rules.types.update')->whereNumber('hrLeaveType');
Route::post('/hr/leave-rules/holidays', [LeaveRulesController::class, 'storeHolidays'])->name('hr.leave-rules.holidays.store');
Route::put('/hr/leave-rules/holidays/confirm', [LeaveRulesController::class, 'confirmHolidays'])->name('hr.leave-rules.holidays.confirm');
Route::delete('/hr/leave-rules/holidays/{hrHoliday}', [LeaveRulesController::class, 'destroyHoliday'])->name('hr.leave-rules.holidays.destroy')->whereNumber('hrHoliday');
Route::put('/hr/leave-rules/settings', [LeaveRulesController::class, 'saveSettings'])->name('hr.leave-rules.settings');
Route::put('/hr/leave-rules/carry-forward', [LeaveRulesController::class, 'decideAllCarry'])->name('hr.leave-carry.decide-all');
Route::put('/hr/leave-rules/carry-forward/{leaveAdjustment}', [LeaveRulesController::class, 'decideCarry'])->name('hr.leave-carry.decide')->whereNumber('leaveAdjustment');

Route::post('/hr/comp-off', [LeaveRulesController::class, 'storeCompOff'])->name('hr.comp-off.store');
Route::put('/hr/comp-off/{hrCompOffCredit}/decision', [LeaveRulesController::class, 'decideCompOff'])->name('hr.comp-off.decide')->whereNumber('hrCompOffCredit');

Route::post('/hr/leave-encashments', [LeaveEncashmentController::class, 'store'])->name('hr.leave-encashments.store');
Route::put('/hr/leave-encashments/{encashment}/decision', [LeaveEncashmentController::class, 'decide'])->name('hr.leave-encashments.decide')->whereNumber('encashment');
Route::put('/hr/leave-encashments/divisor/{company}', [LeaveEncashmentController::class, 'saveDivisor'])->name('hr.leave-encashments.divisor')->whereNumber('company');
