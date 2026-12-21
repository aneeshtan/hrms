<?php

use App\Http\Controllers\Hr\NoticeSettingsController;
use Illuminate\Support\Facades\Route;

// Email notices: a person's own choice, what HR for the group sends by email, and a test message to oneself.
Route::get('/hr/notices', [NoticeSettingsController::class, 'edit'])->name('hr.notices.edit');
Route::put('/hr/notices', [NoticeSettingsController::class, 'update'])->name('hr.notices.update');
Route::put('/hr/notices/group', [NoticeSettingsController::class, 'updateGroup'])->name('hr.notices.group');
Route::post('/hr/notices/test', [NoticeSettingsController::class, 'test'])->name('hr.notices.test')->middleware('throttle:6,10');
