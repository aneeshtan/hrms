<?php

use App\Http\Controllers\Hr\LinkedInstallsController;
use App\Http\Controllers\Hr\LinkTransfersController;
use Illuminate\Support\Facades\Route;

// Linked installs (LinkedInstallsController): pairing with a head office or subsidiaries, what is shared, the sync log.
// HR for the whole group and administrators only. Transfers of a person between linked installs
// (LinkTransfersController): started and approved by HR who looks after the person, decided by HR for the whole group.
Route::prefix('/hr/linked-installs')->name('hr.links.')->middleware('throttle:staff')->group(function (): void {
    Route::get('/', [LinkedInstallsController::class, 'index'])->name('index');
    Route::put('/name', [LinkedInstallsController::class, 'rename'])->name('rename');
    Route::post('/invitations', [LinkedInstallsController::class, 'invite'])->middleware('throttle:10,1')->name('invite');
    Route::post('/connect', [LinkedInstallsController::class, 'connect'])->middleware('throttle:10,1')->name('connect');

    Route::get('/transfers', [LinkTransfersController::class, 'index'])->name('transfers.index');
    Route::post('/transfers', [LinkTransfersController::class, 'store'])->name('transfers.store');
    Route::get('/transfers/{transfer}', [LinkTransfersController::class, 'show'])->whereNumber('transfer')->name('transfers.show');
    Route::post('/transfers/{transfer}/approve', [LinkTransfersController::class, 'approve'])->whereNumber('transfer')->name('transfers.approve');
    Route::post('/transfers/{transfer}/cancel', [LinkTransfersController::class, 'cancel'])->whereNumber('transfer')->name('transfers.cancel');
    Route::post('/transfers/{transfer}/accept', [LinkTransfersController::class, 'accept'])->whereNumber('transfer')->name('transfers.accept');
    Route::post('/transfers/{transfer}/decline', [LinkTransfersController::class, 'decline'])->whereNumber('transfer')->name('transfers.decline');

    Route::get('/{link}', [LinkedInstallsController::class, 'show'])->whereNumber('link')->name('show');
    Route::put('/{link}/sharing', [LinkedInstallsController::class, 'sharing'])->whereNumber('link')->name('sharing');
    Route::post('/{link}/pay/request', [LinkedInstallsController::class, 'requestPay'])->whereNumber('link')->name('pay.request');
    Route::post('/{link}/pay/approve', [LinkedInstallsController::class, 'approvePay'])->whereNumber('link')->name('pay.approve');
    Route::post('/{link}/pay/off', [LinkedInstallsController::class, 'payOff'])->whereNumber('link')->name('pay.off');
    Route::post('/{link}/sync', [LinkedInstallsController::class, 'syncNow'])->whereNumber('link')->middleware('throttle:6,1')->name('sync');
    Route::post('/{link}/pause', [LinkedInstallsController::class, 'pause'])->whereNumber('link')->name('pause');
    Route::post('/{link}/resume', [LinkedInstallsController::class, 'resume'])->whereNumber('link')->name('resume');
    Route::post('/{link}/rotate', [LinkedInstallsController::class, 'rotate'])->whereNumber('link')->middleware('throttle:6,1')->name('rotate');
    Route::post('/{link}/end', [LinkedInstallsController::class, 'end'])->whereNumber('link')->name('end');
    Route::post('/{link}/erase', [LinkedInstallsController::class, 'erase'])->whereNumber('link')->name('erase');
    Route::post('/{link}/erase-request', [LinkedInstallsController::class, 'askToErase'])->whereNumber('link')->name('erase-request');
});
