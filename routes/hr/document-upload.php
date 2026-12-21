<?php

use App\Http\Controllers\Hr\DocumentUploadController;
use Illuminate\Support\Facades\Route;

// Staff documents uploaded many at a time, checked on a review table and filed on the employee records. manage_hr only.
Route::get('/hr/document-upload', [DocumentUploadController::class, 'index'])->name('hr.document-upload.index');
Route::post('/hr/document-upload', [DocumentUploadController::class, 'store'])->name('hr.document-upload.store');
Route::put('/hr/document-upload', [DocumentUploadController::class, 'update'])->name('hr.document-upload.update');
Route::delete('/hr/document-upload/{upload}', [DocumentUploadController::class, 'destroy'])->name('hr.document-upload.destroy')->whereNumber('upload');
