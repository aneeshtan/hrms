<?php

use App\Http\Controllers\Hr\GroupController;
use Illuminate\Support\Facades\Route;

// Group (GroupController): a head office's view of itself and its linked subsidiaries. HR for the whole group and
// administrators only. The directory download has no file extension in its address.
Route::prefix('/hr/group')->name('hr.group.')->middleware('throttle:staff')->group(function (): void {
    Route::get('/', [GroupController::class, 'index'])->name('index');
    Route::get('/directory/download/{format}', [GroupController::class, 'download'])->whereIn('format', ['xlsx', 'csv'])->name('download');
});
