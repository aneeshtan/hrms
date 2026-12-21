<?php

use App\Http\Controllers\Hr\PositionController;
use Illuminate\Support\Facades\Route;

// Positions: budgeted seats HR keeps per company and department, on a tab of Organisation. A person is put in a
// position from their staff file.
Route::get('/hr/organisation/positions', [PositionController::class, 'index'])->name('hr.organisation.positions.index');
Route::post('/hr/organisation/positions', [PositionController::class, 'store'])->name('hr.organisation.positions.store');
Route::put('/hr/organisation/positions/{hrPosition}', [PositionController::class, 'update'])->name('hr.organisation.positions.update')->whereNumber('hrPosition');
Route::put('/hr/people/{member}/position', [PositionController::class, 'assign'])->name('hr.people.position')->whereNumber('member');
