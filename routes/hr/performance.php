<?php

use App\Http\Controllers\Hr\PerformanceController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/performance', [PerformanceController::class, 'index'])->name('hr.performance.index');
Route::post('/hr/performance/cycles', [PerformanceController::class, 'storeCycle'])->name('hr.performance.cycles.store');
Route::put('/hr/performance/cycles/{cycle}', [PerformanceController::class, 'updateCycle'])->name('hr.performance.cycles.update')->whereNumber('cycle');
Route::put('/hr/performance/cycles/{cycle}/phase', [PerformanceController::class, 'advanceCycle'])->name('hr.performance.cycles.advance')->whereNumber('cycle');

Route::get('/hr/performance/ratings/template', [PerformanceController::class, 'ratingsTemplate'])->name('hr.performance.ratings.template');
Route::post('/hr/performance/ratings/check', [PerformanceController::class, 'checkRatings'])->name('hr.performance.ratings.check');
Route::post('/hr/performance/ratings/apply', [PerformanceController::class, 'applyRatings'])->name('hr.performance.ratings.apply');

Route::get('/hr/performance/pips/{pip}', [PerformanceController::class, 'showPip'])->name('hr.performance.pips.show')->whereNumber('pip');
Route::put('/hr/performance/pips/{pip}', [PerformanceController::class, 'updatePip'])->name('hr.performance.pips.update')->whereNumber('pip');

Route::put('/hr/performance/goals/{goal}', [PerformanceController::class, 'updateGoal'])->name('hr.performance.goals.update')->whereNumber('goal');
Route::delete('/hr/performance/goals/{goal}', [PerformanceController::class, 'destroyGoal'])->name('hr.performance.goals.destroy')->whereNumber('goal');

Route::get('/hr/performance/{appraisal}', [PerformanceController::class, 'show'])->name('hr.performance.show')->whereNumber('appraisal');
Route::post('/hr/performance/{appraisal}/goals', [PerformanceController::class, 'storeGoal'])->name('hr.performance.goals.store')->whereNumber('appraisal');
Route::put('/hr/performance/{appraisal}/goals/submit', [PerformanceController::class, 'submitGoals'])->name('hr.performance.goals.submit')->whereNumber('appraisal');
Route::put('/hr/performance/{appraisal}/goals/decision', [PerformanceController::class, 'decideGoals'])->name('hr.performance.goals.decide')->whereNumber('appraisal');
Route::put('/hr/performance/{appraisal}/check-in', [PerformanceController::class, 'checkIn'])->name('hr.performance.check-in')->whereNumber('appraisal');
Route::put('/hr/performance/{appraisal}/self-rating', [PerformanceController::class, 'rateSelf'])->name('hr.performance.rate-self')->whereNumber('appraisal');
Route::put('/hr/performance/{appraisal}/manager-rating', [PerformanceController::class, 'rateAsManager'])->name('hr.performance.rate-manager')->whereNumber('appraisal');
Route::post('/hr/performance/{appraisal}/calibration', [PerformanceController::class, 'calibrate'])->name('hr.performance.calibrate')->whereNumber('appraisal');
Route::put('/hr/performance/{appraisal}/close-without-rating', [PerformanceController::class, 'closeWithoutRating'])->name('hr.performance.close-without-rating')->whereNumber('appraisal');
Route::post('/hr/performance/{appraisal}/pip', [PerformanceController::class, 'decidePip'])->name('hr.performance.pip.decide')->whereNumber('appraisal');
