<?php

use App\Http\Controllers\Hr\ExpenseClaimController;
use App\Http\Controllers\Hr\TravelController;
use Illuminate\Support\Facades\Route;

// Travel & expenses: trips a manager (and, abroad, the department head) approves and the travel desk books; the
// travel policy HR keeps; expense claims with receipts. The blank claim form download has no file extension.
Route::get('/hr/travel', [TravelController::class, 'index'])->name('hr.travel.index');
Route::post('/hr/travel/trips', [TravelController::class, 'store'])->name('hr.travel.trips.store');
Route::post('/hr/travel/trips/{trip}/submit', [TravelController::class, 'submit'])->name('hr.travel.trips.submit')->whereNumber('trip');
Route::post('/hr/travel/trips/{trip}/approve', [TravelController::class, 'approve'])->name('hr.travel.trips.approve')->whereNumber('trip');
Route::post('/hr/travel/trips/{trip}/decline', [TravelController::class, 'decline'])->name('hr.travel.trips.decline')->whereNumber('trip');
Route::put('/hr/travel/trips/{trip}/book', [TravelController::class, 'book'])->name('hr.travel.trips.book')->whereNumber('trip');
Route::post('/hr/travel/trips/{trip}/complete', [TravelController::class, 'complete'])->name('hr.travel.trips.complete')->whereNumber('trip');
Route::post('/hr/travel/trips/{trip}/cancel', [TravelController::class, 'cancel'])->name('hr.travel.trips.cancel')->whereNumber('trip');
Route::put('/hr/travel/policy', [TravelController::class, 'savePolicy'])->name('hr.travel.policy');
Route::get('/hr/travel/claim-form/download', [ExpenseClaimController::class, 'blankForm'])->name('hr.travel.claim-form');
Route::post('/hr/travel/claims', [ExpenseClaimController::class, 'store'])->name('hr.travel.claims.store');
Route::get('/hr/travel/claims/{claim}', [ExpenseClaimController::class, 'show'])->name('hr.travel.claims.show')->whereNumber('claim');
Route::post('/hr/travel/claims/{claim}/lines', [ExpenseClaimController::class, 'addLine'])->name('hr.travel.claims.lines.store')->whereNumber('claim');
Route::post('/hr/travel/claims/{claim}/lines/{line}/documents', [ExpenseClaimController::class, 'addDocuments'])->name('hr.travel.claims.lines.documents')->whereNumber(['claim', 'line']);
Route::delete('/hr/travel/claims/{claim}/lines/{line}', [ExpenseClaimController::class, 'removeLine'])->name('hr.travel.claims.lines.destroy')->whereNumber(['claim', 'line']);
Route::post('/hr/travel/claims/{claim}/submit', [ExpenseClaimController::class, 'submit'])->name('hr.travel.claims.submit')->whereNumber('claim');
Route::post('/hr/travel/claims/{claim}/approve', [ExpenseClaimController::class, 'approve'])->name('hr.travel.claims.approve')->whereNumber('claim');
Route::put('/hr/travel/claims/{claim}/settle', [ExpenseClaimController::class, 'settle'])->name('hr.travel.claims.settle')->whereNumber('claim');
Route::post('/hr/travel/claims/{claim}/decline', [ExpenseClaimController::class, 'decline'])->name('hr.travel.claims.decline')->whereNumber('claim');
