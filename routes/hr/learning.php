<?php

use App\Http\Controllers\Hr\LearningController;
use Illuminate\Support\Facades\Route;

// Learning: everyone takes the courses given to them or chosen from the catalogue; building courses, reports and
// checking certificates need manage_hr.
Route::get('/hr/learning', [LearningController::class, 'index'])->name('hr.learning.index');
Route::post('/hr/learning/courses', [LearningController::class, 'store'])->name('hr.learning.courses.store');
Route::get('/hr/learning/courses/{course}', [LearningController::class, 'show'])->name('hr.learning.courses.show')->whereNumber('course');
Route::get('/hr/learning/courses/{course}/edit', [LearningController::class, 'edit'])->name('hr.learning.courses.edit')->whereNumber('course');
Route::put('/hr/learning/courses/{course}', [LearningController::class, 'update'])->name('hr.learning.courses.update')->whereNumber('course');
Route::put('/hr/learning/courses/{course}/status', [LearningController::class, 'status'])->name('hr.learning.courses.status')->whereNumber('course');
Route::post('/hr/learning/courses/{course}/enrol', [LearningController::class, 'enrol'])->name('hr.learning.courses.enrol')->whereNumber('course');
Route::post('/hr/learning/courses/{course}/steps', [LearningController::class, 'storeStep'])->name('hr.learning.steps.store')->whereNumber('course');
Route::put('/hr/learning/steps/{step}/move', [LearningController::class, 'moveStep'])->name('hr.learning.steps.move')->whereNumber('step');
Route::delete('/hr/learning/steps/{step}', [LearningController::class, 'destroyStep'])->name('hr.learning.steps.destroy')->whereNumber('step');
Route::post('/hr/learning/steps/{step}/done', [LearningController::class, 'done'])->name('hr.learning.steps.done')->whereNumber('step');
Route::get('/hr/learning/steps/{step}/open', [LearningController::class, 'open'])->name('hr.learning.steps.open')->whereNumber('step')->middleware('throttle:downloads');
Route::post('/hr/learning/courses/{course}/questions', [LearningController::class, 'storeQuestion'])->name('hr.learning.questions.store')->whereNumber('course');
Route::delete('/hr/learning/questions/{question}', [LearningController::class, 'destroyQuestion'])->name('hr.learning.questions.destroy')->whereNumber('question');
Route::post('/hr/learning/courses/{course}/quiz', [LearningController::class, 'startQuiz'])->name('hr.learning.quiz.start')->whereNumber('course');
Route::get('/hr/learning/attempts/{attempt}', [LearningController::class, 'attempt'])->name('hr.learning.attempts.show')->whereNumber('attempt');
Route::post('/hr/learning/attempts/{attempt}', [LearningController::class, 'submit'])->name('hr.learning.attempts.submit')->whereNumber('attempt');
Route::get('/hr/learning/enrolments/{enrolment}/certificate', [LearningController::class, 'certificate'])->name('hr.learning.certificate')->whereNumber('enrolment')->middleware('throttle:downloads');
