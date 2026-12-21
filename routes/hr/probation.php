<?php

use App\Http\Controllers\Hr\ProbationController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/movements/probation', [ProbationController::class, 'index'])->name('hr.movements.probation.index');
Route::put('/hr/movements/probation/rules', [ProbationController::class, 'saveRule'])->name('hr.movements.probation.rules');
Route::post('/hr/movements/probation/people/{member}', [ProbationController::class, 'start'])->name('hr.movements.probation.start')->whereNumber('member');
Route::get('/hr/movements/probation/{hrProbationReview}', [ProbationController::class, 'show'])->name('hr.movements.probation.show')->whereNumber('hrProbationReview');
Route::post('/hr/movements/probation/{hrProbationReview}/recommend', [ProbationController::class, 'recommend'])->name('hr.movements.probation.recommend')->whereNumber('hrProbationReview');
Route::post('/hr/movements/probation/{hrProbationReview}/approve', [ProbationController::class, 'approve'])->name('hr.movements.probation.approve')->whereNumber('hrProbationReview');
Route::post('/hr/movements/probation/{hrProbationReview}/send-back', [ProbationController::class, 'sendBack'])->name('hr.movements.probation.send-back')->whereNumber('hrProbationReview');
