<?php

use App\Http\Controllers\Hr\AssetController;
use Illuminate\Support\Facades\Route;

// Company assets issued to people, on a tab of Organisation; and the override HR records on an exit whose leaver
// still holds assets.
Route::get('/hr/organisation/assets', [AssetController::class, 'index'])->name('hr.organisation.assets.index');
Route::post('/hr/organisation/assets', [AssetController::class, 'store'])->name('hr.organisation.assets.store');
Route::put('/hr/organisation/assets/kinds', [AssetController::class, 'kinds'])->name('hr.organisation.assets.kinds');
Route::put('/hr/organisation/assets/{hrAsset}', [AssetController::class, 'update'])->name('hr.organisation.assets.update')->whereNumber('hrAsset');
Route::post('/hr/organisation/assets/{hrAsset}/issue', [AssetController::class, 'issue'])->name('hr.organisation.assets.issue')->whereNumber('hrAsset');
Route::post('/hr/organisation/assets/{hrAsset}/return', [AssetController::class, 'takeBack'])->name('hr.organisation.assets.return')->whereNumber('hrAsset');
Route::post('/hr/organisation/assets/{hrAsset}/write-off', [AssetController::class, 'writeOff'])->name('hr.organisation.assets.write-off')->whereNumber('hrAsset');
Route::post('/hr/exit/{separation}/assets-override', [AssetController::class, 'override'])->name('hr.exits.assets-override')->whereNumber('separation');
