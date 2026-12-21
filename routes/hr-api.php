<?php

use App\Hr\Integrations\ApiClients;
use App\Http\Controllers\Hr\Api\AttendanceController;
use App\Http\Controllers\Hr\Api\LeaveController;
use App\Http\Controllers\Hr\Api\LinkApiController;
use App\Http\Controllers\Hr\Api\MovementsController;
use App\Http\Controllers\Hr\Api\OrganisationController;
use App\Http\Controllers\Hr\Api\PayrollController;
use App\Http\Controllers\Hr\Api\PeopleController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// The HR API, version 1 (App\Hr\Integrations\ApiClients): JSON for a payroll provider, an ERP or an identity system.
// A hashed Bearer token names the client; no staff session is started, so no CSRF token applies (and
// the path is in the CSRF except list in bootstrap/app.php). Every call is limited by address (AppServiceProvider), and
// each client by its own budget (AuthenticateHrApiClient). Every route names the permission it needs.
Route::prefix('/api/hr/v1')->name('api.hr.v1.')
    ->middleware(['hr.api.shape', 'throttle:hr-api-guard', 'hr.api'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->group(function (): void {
        Route::get('/organisation', [OrganisationController::class, 'show'])->middleware('hr.api.scope:'.ApiClients::READ_ORGANISATION)->name('organisation');
        Route::get('/people', [PeopleController::class, 'index'])->middleware('hr.api.scope:'.ApiClients::READ_PEOPLE)->name('people.index');
        Route::get('/people/{person}', [PeopleController::class, 'show'])->whereNumber('person')->middleware('hr.api.scope:'.ApiClients::READ_PEOPLE)->name('people.show');
        Route::get('/leave-requests', [LeaveController::class, 'requests'])->middleware('hr.api.scope:'.ApiClients::READ_LEAVE)->name('leave-requests');
        Route::get('/leave-balances', [LeaveController::class, 'balances'])->middleware('hr.api.scope:'.ApiClients::READ_LEAVE)->name('leave-balances');
        Route::get('/attendance-days', [AttendanceController::class, 'days'])->middleware('hr.api.scope:'.ApiClients::READ_ATTENDANCE)->name('attendance-days');
        Route::post('/attendance-punches', [AttendanceController::class, 'punches'])->middleware('hr.api.scope:'.ApiClients::WRITE_ATTENDANCE)->name('attendance-punches');
        Route::get('/movements', [MovementsController::class, 'index'])->middleware('hr.api.scope:'.ApiClients::READ_MOVEMENTS)->name('movements');
        Route::get('/payroll-runs', [PayrollController::class, 'runs'])->middleware('hr.api.scope:'.ApiClients::READ_PAYROLL_INPUTS)->name('payroll-runs');
        Route::get('/payroll-runs/{run}/inputs', [PayrollController::class, 'inputs'])->whereNumber('run')->middleware('hr.api.scope:'.ApiClients::READ_PAYROLL_INPUTS)->name('payroll-inputs');
    });

// Linked installs (App\Hr\Links): another install of this HR system, on its own domain and database, calling this one.
// Pairing carries a one-time invitation token; every other call is signed with the link's secret (AuthenticateHrLink).
// No staff session, no CSRF token (the path is in the CSRF except list in bootstrap/app.php), the HR API's error shape.
Route::prefix('/api/hr/link/v1')->name('api.hr.link.v1.')
    ->middleware(['hr.api.shape', 'throttle:hr-api-guard'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->group(function (): void {
        Route::post('/pair', [LinkApiController::class, 'pair'])->middleware('throttle:hr-link-pair')->name('pair');
        Route::middleware('hr.link')->group(function (): void {
            Route::post('/sync', [LinkApiController::class, 'sync'])->name('sync');
            Route::post('/notice', [LinkApiController::class, 'notice'])->name('notice');
            Route::post('/transfer', [LinkApiController::class, 'transfer'])->name('transfer');
        });
    });
