<?php

use App\Http\Controllers\Edition\StaffAccountsController;
use Illuminate\Support\Facades\Route;

// Staff accounts: needs manage_team.
Route::get('/hr/accounts', [StaffAccountsController::class, 'index'])->name('hr.accounts.index');
Route::post('/hr/accounts', [StaffAccountsController::class, 'store'])->name('hr.accounts.store');
Route::get('/hr/accounts/{user}', [StaffAccountsController::class, 'edit'])->name('hr.accounts.edit')->whereNumber('user');
Route::put('/hr/accounts/{user}', [StaffAccountsController::class, 'update'])->name('hr.accounts.update')->whereNumber('user');
Route::post('/hr/accounts/{user}/disable', [StaffAccountsController::class, 'disable'])->name('hr.accounts.disable')->whereNumber('user');
Route::post('/hr/accounts/{user}/enable', [StaffAccountsController::class, 'enable'])->name('hr.accounts.enable')->whereNumber('user');
Route::post('/hr/accounts/departments', [StaffAccountsController::class, 'storeDepartment'])->name('hr.accounts.departments.store');
Route::put('/hr/accounts/departments/{department}', [StaffAccountsController::class, 'renameDepartment'])->name('hr.accounts.departments.update')->whereNumber('department');
