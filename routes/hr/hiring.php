<?php

use App\Http\Controllers\Hr\HiringApplicationController;
use App\Http\Controllers\Hr\HiringController;
use App\Http\Controllers\Hr\HiringOfferController;
use Illuminate\Support\Facades\Route;

// Hiring: requisitions a manager or HR raises and the manager then HR approves; candidates, applications and
// interviews; offers checked against the salary range; and the hand-off to onboarding. The offer letter download has
// no file extension.
Route::get('/hr/hiring', [HiringController::class, 'index'])->name('hr.hiring.index');
Route::put('/hr/hiring/settings', [HiringController::class, 'settings'])->name('hr.hiring.settings');
Route::post('/hr/hiring/requisitions', [HiringController::class, 'store'])->name('hr.hiring.requisitions.store');
Route::get('/hr/hiring/requisitions/{requisition}', [HiringController::class, 'show'])->name('hr.hiring.requisitions.show')->whereNumber('requisition');
Route::post('/hr/hiring/requisitions/{requisition}/submit', [HiringController::class, 'submit'])->name('hr.hiring.requisitions.submit')->whereNumber('requisition');
Route::put('/hr/hiring/requisitions/{requisition}/decide', [HiringController::class, 'decide'])->name('hr.hiring.requisitions.decide')->whereNumber('requisition');
Route::post('/hr/hiring/requisitions/{requisition}/close', [HiringController::class, 'close'])->name('hr.hiring.requisitions.close')->whereNumber('requisition');
Route::put('/hr/hiring/requisitions/{requisition}/criteria', [HiringController::class, 'criteria'])->name('hr.hiring.requisitions.criteria')->whereNumber('requisition');
Route::post('/hr/hiring/requisitions/{requisition}/applications', [HiringApplicationController::class, 'store'])->name('hr.hiring.applications.store')->whereNumber('requisition');
Route::post('/hr/hiring/candidates', [HiringApplicationController::class, 'candidate'])->name('hr.hiring.candidates.store');
Route::post('/hr/hiring/candidates/{candidate}/cv', [HiringApplicationController::class, 'cv'])->name('hr.hiring.candidates.cv')->whereNumber('candidate');
Route::get('/hr/hiring/applications/{application}', [HiringApplicationController::class, 'show'])->name('hr.hiring.applications.show')->whereNumber('application');
Route::put('/hr/hiring/applications/{application}/stage', [HiringApplicationController::class, 'stage'])->name('hr.hiring.applications.stage')->whereNumber('application');
Route::post('/hr/hiring/applications/{application}/interviews', [HiringApplicationController::class, 'schedule'])->name('hr.hiring.interviews.store')->whereNumber('application');
Route::put('/hr/hiring/interviews/{interview}/evaluation', [HiringApplicationController::class, 'evaluate'])->name('hr.hiring.interviews.evaluate')->whereNumber('interview');
Route::post('/hr/hiring/applications/{application}/offers', [HiringOfferController::class, 'store'])->name('hr.hiring.offers.store')->whereNumber('application');
Route::put('/hr/hiring/offers/{offer}', [HiringOfferController::class, 'update'])->name('hr.hiring.offers.update')->whereNumber('offer');
Route::get('/hr/hiring/offers/{offer}/download', [HiringOfferController::class, 'download'])->name('hr.hiring.offers.download')->whereNumber('offer');
Route::post('/hr/hiring/applications/{application}/onboard', [HiringOfferController::class, 'onboard'])->name('hr.hiring.applications.onboard')->whereNumber('application');
Route::put('/hr/hiring/referrals/{reward}', [HiringOfferController::class, 'referral'])->name('hr.hiring.referrals.update')->whereNumber('reward');
