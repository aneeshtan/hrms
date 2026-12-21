<?php

use App\Http\Controllers\Hr\OrganisationController;
use App\Http\Controllers\Hr\StaffFileController;
use Illuminate\Support\Facades\Route;

Route::get('/hr/organisation', [OrganisationController::class, 'index'])->name('hr.organisation.index');
Route::post('/hr/organisation/companies', [OrganisationController::class, 'storeCompany'])->name('hr.organisation.companies.store');
Route::put('/hr/organisation/companies/{hrCompany}', [OrganisationController::class, 'updateCompany'])->name('hr.organisation.companies.update')->whereNumber('hrCompany');
Route::post('/hr/organisation/grades', [OrganisationController::class, 'storeGrade'])->name('hr.organisation.grades.store');
Route::post('/hr/organisation/grades/standard', [OrganisationController::class, 'standardGrades'])->name('hr.organisation.grades.standard');
Route::put('/hr/organisation/grades/{hrGrade}', [OrganisationController::class, 'updateGrade'])->name('hr.organisation.grades.update')->whereNumber('hrGrade');
Route::post('/hr/organisation/cost-centres', [OrganisationController::class, 'storeCostCentre'])->name('hr.organisation.cost-centres.store');
Route::put('/hr/organisation/cost-centres/{hrCostCentre}', [OrganisationController::class, 'updateCostCentre'])->name('hr.organisation.cost-centres.update')->whereNumber('hrCostCentre');

Route::get('/hr/people/{member}/file', [StaffFileController::class, 'show'])->name('hr.people.file')->whereNumber('member');
Route::put('/hr/people/{member}/file/organisation', [StaffFileController::class, 'saveOrganisation'])->name('hr.people.file.organisation')->whereNumber('member');
Route::put('/hr/people/{member}/file/personal', [StaffFileController::class, 'savePersonal'])->name('hr.people.file.personal')->whereNumber('member');
Route::put('/hr/people/{member}/file/bank', [StaffFileController::class, 'saveBank'])->name('hr.people.file.bank')->whereNumber('member');
Route::post('/hr/people/{member}/pay', [StaffFileController::class, 'storePay'])->name('hr.people.pay.store')->whereNumber('member');
Route::post('/hr/people/{member}/dependants', [StaffFileController::class, 'storeDependant'])->name('hr.people.dependants.store')->whereNumber('member');
Route::put('/hr/dependants/{employeeDependant}', [StaffFileController::class, 'updateDependant'])->name('hr.dependants.update')->whereNumber('employeeDependant');
Route::delete('/hr/dependants/{employeeDependant}', [StaffFileController::class, 'destroyDependant'])->name('hr.dependants.destroy')->whereNumber('employeeDependant');
Route::post('/hr/organisation/access', [OrganisationController::class, 'storeAccess'])->name('hr.organisation.access.store');
Route::delete('/hr/organisation/access/{hrAccessGrant}', [OrganisationController::class, 'destroyAccess'])->name('hr.organisation.access.destroy')->whereNumber('hrAccessGrant');
