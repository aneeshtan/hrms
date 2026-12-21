<?php

use App\Http\Controllers\Hr\IntegrationsController;
use Illuminate\Support\Facades\Route;

// Integrations (IntegrationsController): API clients, webhook endpoints, the door scanner's token and the API
// reference. HR for the whole group and administrators only. A normal signed-in page: CSRF applies.
Route::prefix('/hr/integrations')->name('hr.integrations.')->middleware('throttle:staff')->group(function (): void {
    Route::get('/', [IntegrationsController::class, 'index'])->name('index');
    Route::get('/reference', [IntegrationsController::class, 'reference'])->name('reference');
    Route::post('/clients', [IntegrationsController::class, 'storeClient'])->name('clients.store');
    Route::post('/clients/{client}/rotate', [IntegrationsController::class, 'rotateClient'])->whereNumber('client')->name('clients.rotate');
    Route::post('/clients/{client}/revoke', [IntegrationsController::class, 'revokeClient'])->whereNumber('client')->name('clients.revoke');
    Route::post('/endpoints', [IntegrationsController::class, 'storeEndpoint'])->name('endpoints.store');
    Route::post('/endpoints/{endpoint}/rotate', [IntegrationsController::class, 'rotateEndpoint'])->whereNumber('endpoint')->name('endpoints.rotate');
    Route::put('/endpoints/{endpoint}/active', [IntegrationsController::class, 'toggleEndpoint'])->whereNumber('endpoint')->name('endpoints.toggle');
    Route::post('/endpoints/{endpoint}/test', [IntegrationsController::class, 'testEndpoint'])->whereNumber('endpoint')->middleware('throttle:6,1')->name('endpoints.test');
    Route::delete('/endpoints/{endpoint}', [IntegrationsController::class, 'destroyEndpoint'])->whereNumber('endpoint')->name('endpoints.destroy');
    Route::post('/scanner-tokens', [IntegrationsController::class, 'storeScannerToken'])->name('scanner-tokens.store');
    Route::post('/scanner-tokens/{token}/revoke', [IntegrationsController::class, 'revokeScannerToken'])->whereNumber('token')->name('scanner-tokens.revoke');
});
