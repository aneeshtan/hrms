<?php

use App\Http\Controllers\Edition\BrandingController;
use Illuminate\Support\Facades\Route;

// The Branding page (App\Branding\Branding): administrators only.
Route::get('/hr/branding', [BrandingController::class, 'edit'])->name('hr.branding.edit');
Route::post('/hr/branding', [BrandingController::class, 'update'])->name('hr.branding.update');
