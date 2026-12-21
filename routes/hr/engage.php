<?php

use App\Http\Controllers\Hr\RecognitionController;
use App\Http\Controllers\Hr\SurveyController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/surveys', [SurveyController::class, 'index'])->name('hr.surveys.index');
Route::post('/hr/surveys', [SurveyController::class, 'store'])->name('hr.surveys.store');
Route::post('/hr/surveys/defaults', [SurveyController::class, 'defaults'])->name('hr.surveys.defaults');
Route::get('/hr/surveys/answer/{invitation}', [SurveyController::class, 'answer'])->name('hr.surveys.answer')->whereNumber('invitation');
Route::post('/hr/surveys/answer/{invitation}', [SurveyController::class, 'submit'])->name('hr.surveys.submit')->whereNumber('invitation');
Route::delete('/hr/surveys/{survey}', [SurveyController::class, 'destroy'])->name('hr.surveys.destroy')->whereNumber('survey');
Route::post('/hr/surveys/{survey}/send', [SurveyController::class, 'send'])->name('hr.surveys.send')->whereNumber('survey');
Route::get('/hr/surveys/{survey}/results', [SurveyController::class, 'results'])->name('hr.surveys.results')->whereNumber('survey');
Route::get('/hr/surveys/{survey}/responses/{response}', [SurveyController::class, 'response'])->name('hr.surveys.response')->whereNumber(['survey', 'response']);
Route::post('/hr/suggestions', [SurveyController::class, 'suggest'])->name('hr.suggestions.store');
Route::put('/hr/suggestions/{suggestion}', [SurveyController::class, 'updateSuggestion'])->name('hr.suggestions.update')->whereNumber('suggestion');

Route::get('/hr/recognition', [RecognitionController::class, 'index'])->name('hr.recognition.index');
Route::post('/hr/recognition/thanks', [RecognitionController::class, 'thank'])->name('hr.recognition.thanks.store');
Route::put('/hr/recognition/thanks/{thanks}/hide', [RecognitionController::class, 'hideThanks'])->name('hr.recognition.thanks.hide')->whereNumber('thanks');
Route::put('/hr/recognition/values', [RecognitionController::class, 'saveValues'])->name('hr.recognition.values');
Route::post('/hr/recognition/announcements', [RecognitionController::class, 'announce'])->name('hr.recognition.announcements.store');
Route::delete('/hr/recognition/announcements/{announcement}', [RecognitionController::class, 'removeAnnouncement'])->name('hr.recognition.announcements.destroy')->whereNumber('announcement');
Route::post('/hr/recognition/windows', [RecognitionController::class, 'openWindow'])->name('hr.recognition.windows.store');
Route::post('/hr/recognition/nominations', [RecognitionController::class, 'nominate'])->name('hr.recognition.nominations.store');
Route::put('/hr/recognition/nominations/{nomination}', [RecognitionController::class, 'decide'])->name('hr.recognition.nominations.update')->whereNumber('nomination');
Route::get('/hr/recognition/nominations/{nomination}/certificate', [RecognitionController::class, 'certificate'])->name('hr.recognition.nominations.certificate')->whereNumber('nomination');
