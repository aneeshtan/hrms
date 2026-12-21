<?php

use App\Http\Controllers\Hr\ApprovalsController;
use Illuminate\Support\Facades\Route;

// Approvals: per-company approval steps, reminders and escalations (under Leave rules), and delegations.
Route::get('/hr/leave-rules/approvals', [ApprovalsController::class, 'index'])->name('hr.leave-rules.approvals');
Route::put('/hr/leave-rules/approvals/{section}', [ApprovalsController::class, 'save'])->name('hr.leave-rules.approvals.save')->whereIn('section', ['leave', 'trips', 'escalation']);
Route::post('/hr/delegations', [ApprovalsController::class, 'storeDelegation'])->name('hr.delegations.store');
Route::delete('/hr/delegations/{hrApprovalDelegation}', [ApprovalsController::class, 'endDelegation'])->name('hr.delegations.end')->whereNumber('hrApprovalDelegation');
