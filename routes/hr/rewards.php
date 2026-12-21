<?php

use App\Http\Controllers\Hr\BonusController;
use App\Http\Controllers\Hr\CompReviewController;
use App\Http\Controllers\Hr\RewardLetterController;
use App\Http\Controllers\Hr\RewardsController;
use Illuminate\Support\Facades\Route;

// Rewards & compensation: salary ranges and minimum wages, the compensation review, benefits, bonus, reward letters
// and job evaluation. Everything is for Manage HR except a manager's team view of an open review and a person's own
// letter download. Downloads have no file extension so they reach the application.
Route::get('/hr/rewards', [RewardsController::class, 'index'])->name('hr.rewards.index');
Route::get('/hr/rewards/pay-position', [RewardsController::class, 'payPosition'])->name('hr.rewards.pay-position');
Route::post('/hr/rewards/range-sets', [RewardsController::class, 'storeSet'])->name('hr.rewards.range-sets.store');
Route::get('/hr/rewards/range-sets/template', [RewardsController::class, 'rangeTemplate'])->name('hr.rewards.range-sets.template');
Route::get('/hr/rewards/range-sets/{rangeSet}', [RewardsController::class, 'showSet'])->name('hr.rewards.range-sets.show')->whereNumber('rangeSet');
Route::post('/hr/rewards/range-sets/{rangeSet}/ranges', [RewardsController::class, 'storeRange'])->name('hr.rewards.ranges.store')->whereNumber('rangeSet');
Route::delete('/hr/rewards/ranges/{salaryRange}', [RewardsController::class, 'destroyRange'])->name('hr.rewards.ranges.destroy')->whereNumber('salaryRange');
Route::post('/hr/rewards/range-sets/{rangeSet}/check', [RewardsController::class, 'checkRanges'])->name('hr.rewards.range-sets.check')->whereNumber('rangeSet');
Route::post('/hr/rewards/range-sets/{rangeSet}/apply', [RewardsController::class, 'applyRanges'])->name('hr.rewards.range-sets.apply')->whereNumber('rangeSet');
Route::post('/hr/rewards/range-sets/{rangeSet}/submit', [RewardsController::class, 'submitSet'])->name('hr.rewards.range-sets.submit')->whereNumber('rangeSet');
Route::post('/hr/rewards/range-sets/{rangeSet}/approve', [RewardsController::class, 'approveSet'])->name('hr.rewards.range-sets.approve')->whereNumber('rangeSet');
Route::post('/hr/rewards/minimum-wages', [RewardsController::class, 'storeWage'])->name('hr.rewards.wages.store');
Route::delete('/hr/rewards/minimum-wages/{minimumWage}', [RewardsController::class, 'destroyWage'])->name('hr.rewards.wages.destroy')->whereNumber('minimumWage');

Route::get('/hr/rewards/benefits', [RewardsController::class, 'benefits'])->name('hr.rewards.benefits');
Route::post('/hr/rewards/benefits', [RewardsController::class, 'storeBenefit'])->name('hr.rewards.benefits.store');
Route::put('/hr/rewards/benefits/{benefit}', [RewardsController::class, 'updateBenefit'])->name('hr.rewards.benefits.update')->whereNumber('benefit');
Route::post('/hr/rewards/enrolments', [RewardsController::class, 'enrol'])->name('hr.rewards.enrolments.store');
Route::put('/hr/rewards/enrolments/{enrolment}', [RewardsController::class, 'endEnrolment'])->name('hr.rewards.enrolments.end')->whereNumber('enrolment');

Route::get('/hr/rewards/jobs', [RewardsController::class, 'jobs'])->name('hr.rewards.jobs');
Route::get('/hr/rewards/jobs/compare', [RewardsController::class, 'compareJobs'])->name('hr.rewards.jobs.compare');
Route::post('/hr/rewards/jobs', [RewardsController::class, 'storeJob'])->name('hr.rewards.jobs.store');
Route::put('/hr/rewards/jobs/{jobDescription}', [RewardsController::class, 'updateJob'])->name('hr.rewards.jobs.update')->whereNumber('jobDescription');
Route::put('/hr/rewards/job-factors', [RewardsController::class, 'saveFactors'])->name('hr.rewards.jobs.factors');
Route::post('/hr/rewards/jobs/assign', [RewardsController::class, 'assignJob'])->name('hr.rewards.jobs.assign');

Route::post('/hr/rewards/reviews', [CompReviewController::class, 'store'])->name('hr.rewards.reviews.store');
Route::get('/hr/rewards/reviews/{review}', [CompReviewController::class, 'show'])->name('hr.rewards.reviews.show')->whereNumber('review');
Route::put('/hr/rewards/reviews/{review}', [CompReviewController::class, 'update'])->name('hr.rewards.reviews.update')->whereNumber('review');
Route::put('/hr/rewards/review-lines/{line}', [CompReviewController::class, 'calibrate'])->name('hr.rewards.review-lines.calibrate')->whereNumber('line');
Route::get('/hr/rewards/reviews/{review}/team', [CompReviewController::class, 'team'])->name('hr.rewards.reviews.team')->whereNumber('review');
Route::put('/hr/rewards/review-lines/{line}/manager', [CompReviewController::class, 'adjust'])->name('hr.rewards.review-lines.adjust')->whereNumber('line');
Route::get('/hr/rewards/reviews/{review}/download', [CompReviewController::class, 'download'])->name('hr.rewards.reviews.download')->whereNumber('review');
Route::post('/hr/rewards/reviews/{review}/check', [CompReviewController::class, 'check'])->name('hr.rewards.reviews.check')->whereNumber('review');
Route::post('/hr/rewards/reviews/{review}/apply', [CompReviewController::class, 'apply'])->name('hr.rewards.reviews.apply')->whereNumber('review');
Route::post('/hr/rewards/reviews/{review}/finalise', [CompReviewController::class, 'finalise'])->name('hr.rewards.reviews.finalise')->whereNumber('review');

Route::put('/hr/rewards/bonus-rules', [BonusController::class, 'saveRules'])->name('hr.rewards.bonus.rules');
Route::post('/hr/rewards/bonus', [BonusController::class, 'store'])->name('hr.rewards.bonus.store');
Route::get('/hr/rewards/bonus/{run}', [BonusController::class, 'show'])->name('hr.rewards.bonus.show')->whereNumber('run');
Route::post('/hr/rewards/bonus/{run}/recalculate', [BonusController::class, 'recalculate'])->name('hr.rewards.bonus.recalculate')->whereNumber('run');
Route::post('/hr/rewards/bonus/{run}/approve', [BonusController::class, 'approve'])->name('hr.rewards.bonus.approve')->whereNumber('run');
Route::get('/hr/rewards/bonus/{run}/download', [BonusController::class, 'download'])->name('hr.rewards.bonus.download')->whereNumber('run');

Route::get('/hr/rewards/letters', [RewardLetterController::class, 'index'])->name('hr.rewards.letters.index');
Route::put('/hr/rewards/letter-templates', [RewardLetterController::class, 'saveTemplates'])->name('hr.rewards.letters.templates');
Route::post('/hr/rewards/letters/prepare', [RewardLetterController::class, 'prepare'])->name('hr.rewards.letters.prepare');
Route::post('/hr/rewards/letters/issue-all', [RewardLetterController::class, 'issueAll'])->name('hr.rewards.letters.issue-all');
Route::put('/hr/rewards/letters/{letter}', [RewardLetterController::class, 'update'])->name('hr.rewards.letters.update')->whereNumber('letter');
Route::get('/hr/rewards/letters/{letter}/download', [RewardLetterController::class, 'download'])->name('hr.rewards.letters.download')->whereNumber('letter');
