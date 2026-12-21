<?php

use App\Http\Controllers\AccountAvatarController;
use App\Http\Controllers\AccountPasswordController;
use App\Http\Controllers\AccountSetupController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Demo\HrmsDemoController;
use App\Http\Controllers\DocumentDownloadController;
use App\Http\Controllers\DocumentViewController;
use App\Http\Controllers\Edition\BrandAssetController;
use App\Http\Controllers\Hr\AttendanceImportApiController;
use App\Http\Controllers\Hr\ChecklistController;
use App\Http\Controllers\Hr\DocumentSubmissionController;
use App\Http\Controllers\Hr\HrController;
use App\Http\Controllers\Hr\LeaveController;
use App\Http\Controllers\Hr\LetterCheckController;
use App\Http\Controllers\Hr\LetterController;
use App\Http\Controllers\Portal\NotificationController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

// The home address opens the HR Centre (or asks a visitor to sign in first).
Route::get('/', fn (): RedirectResponse => redirect()->route('hr.index'))->name('front.home');

// Machine import of the door scanner's Daily attendance report (sent by a bot). Same hashed, expiring Bearer token, issued
// with the attendance_import scope.
Route::post('/api/hr/attendance-imports', [AttendanceImportApiController::class, 'store'])
    ->middleware(['throttle:staff', 'machine.token:attendance_import'])
    ->name('api.hr.attendance-imports.store');

// The HR API for outside systems (payroll, ERP, identity), version 1: its own file, with its own token and limits.
require __DIR__.'/hr-api.php';

// Where a bank or an embassy checks that an HR letter is genuine, without a sign-in: only on the public domain
// (LetterCheckController), 20 checks a minute from one address. Extension-free.
Route::get('/letter-check/{code?}', LetterCheckController::class)->where('code', '[A-Za-z0-9-]{12,20}')
    ->middleware(['throttle:public', 'throttle:20,1'])->name('letter-check.show');

// The brand's web app manifest and uploaded pictures (App\Branding\Branding), without a sign-in since the sign-in page
// shows them. Extension-free: the live web server serves .webmanifest and .png addresses itself.
Route::get('/app-manifest', [BrandAssetController::class, 'manifest'])->middleware('throttle:public')->name('brand.manifest');
Route::get('/brand/{image}', [BrandAssetController::class, 'image'])->whereIn('image', ['logo-lockup', 'logo-lockup-on-light', 'logo-mark', 'favicon'])
    ->middleware('throttle:public-assets')->name('brand.image');

// The HRMS demo's front door (App\Demo\HrmsDemo): a visitor chooses who to sign in as. Not found outside the demo
// (HrmsDemoGate), where these addresses are /demo/HRMS/enter.
Route::get('/enter', [HrmsDemoController::class, 'enter'])->middleware('throttle:public')->name('demo.hrms.enter');
Route::post('/enter', [HrmsDemoController::class, 'signIn'])->middleware('throttle:login')->name('demo.hrms.sign-in');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');

    Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'create'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:two-factor');

    Route::middleware('throttle:setup')->group(function () {
        Route::get('/setup/complete', [AccountSetupController::class, 'complete'])->name('setup.complete');
        Route::get('/setup/{token}', [AccountSetupController::class, 'show'])->name('setup.show');
        Route::post('/setup/{token}', [AccountSetupController::class, 'storePassword'])->name('setup.password');
        Route::get('/setup/{token}/two-factor', [AccountSetupController::class, 'showTwoFactor'])->name('setup.two-factor');
        Route::post('/setup/{token}/two-factor', [AccountSetupController::class, 'confirmTwoFactor'])->name('setup.two-factor.confirm');
    });
});

// Signed-in staff pages: the home address, the bell, document downloads, signing out, the person's own account, and the
// People area. / and /portal open the HR Centre.
Route::middleware(['auth', 'staff'])->group(function () {
    Route::get('/portal', fn (): RedirectResponse => redirect()->route('hr.index'))->name('portal.home');
    Route::name('portal.')->group(function (): void {
        Route::get('/portal/notifications', [NotificationController::class, 'index'])->middleware('throttle:staff')->name('notifications.index');
        Route::get('/portal/notifications/{notification}/open', [NotificationController::class, 'open'])->whereUuid('notification')->name('notifications.open');
        Route::post('/portal/notifications/read', [NotificationController::class, 'readAll'])->name('notifications.read');
    });
    Route::get('/documents/{document}/view', DocumentViewController::class)->middleware('throttle:downloads')->name('documents.view');
    Route::get('/documents/{document}', DocumentDownloadController::class)->middleware('throttle:downloads')->name('documents.download');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::put('/account/password', [AccountPasswordController::class, 'update'])->middleware('throttle:password')->name('account.password.update');
    Route::put('/account/avatar', [AccountAvatarController::class, 'update'])->middleware('throttle:uploads')->name('account.avatar.update');

    // The People area.
    Route::middleware(['hr.section', 'hr.money'])->group(function (): void {
        // HR Centre: everyone asks for their own leave; the employee files and staff documents need manage_hr.
        Route::get('/hr', [HrController::class, 'index'])->name('hr.index');
        Route::put('/hr/me', [HrController::class, 'saveOwn'])->name('hr.me.update');
        Route::post('/hr/me/documents', [DocumentSubmissionController::class, 'store'])->name('hr.me.documents.store');
        Route::delete('/hr/me/documents/{submission}', [DocumentSubmissionController::class, 'withdraw'])->name('hr.me.documents.withdraw')->whereNumber('submission');
        Route::put('/hr/document-checks/{submission}', [DocumentSubmissionController::class, 'decide'])->name('hr.document-checks.decide')->whereNumber('submission');
        Route::post('/hr/leave', [LeaveController::class, 'store'])->name('hr.leave.store');
        Route::post('/hr/leave/on-behalf', [LeaveController::class, 'storeOnBehalf'])->name('hr.leave.behalf');
        Route::put('/hr/leave/{leave}/decision', [LeaveController::class, 'decide'])->name('hr.leave.decide')->whereNumber('leave');
        Route::delete('/hr/leave/{leave}', [LeaveController::class, 'cancel'])->name('hr.leave.cancel')->whereNumber('leave');
        Route::put('/hr/leave-allowances', [HrController::class, 'saveAllowances'])->name('hr.allowances.update');
        Route::post('/hr/letters', [LetterController::class, 'store'])->name('hr.letters.store');
        Route::post('/hr/letters/verify', [LetterController::class, 'verify'])->name('hr.letters.verify');
        Route::put('/hr/letters/{letter}', [LetterController::class, 'update'])->name('hr.letters.update')->whereNumber('letter');
        Route::get('/hr/letters/{letter}/download', [LetterController::class, 'pdf'])->name('hr.letters.pdf')->whereNumber('letter')->middleware('throttle:downloads');
        Route::post('/hr/leave-carry-forward', [HrController::class, 'carryForward'])->name('hr.leave.carry-forward');
        Route::post('/hr/people/{member}/leave-adjustments', [HrController::class, 'storeAdjustment'])->name('hr.adjustments.store')->whereNumber('member');
        Route::delete('/hr/leave-adjustments/{leaveAdjustment}', [HrController::class, 'destroyAdjustment'])->name('hr.adjustments.destroy')->whereNumber('leaveAdjustment');
        Route::put('/hr/people/{member}', [HrController::class, 'saveFile'])->name('hr.people.update')->whereNumber('member');
        Route::post('/hr/people/{member}/documents', [HrController::class, 'storeDocument'])->name('hr.documents.store')->whereNumber('member');
        Route::post('/hr/people/{member}/checklists/{kind}', [ChecklistController::class, 'start'])->name('hr.checklists.start')->whereNumber('member')->whereIn('kind', ['onboarding', 'offboarding']);
        Route::post('/hr/people/{member}/tasks', [ChecklistController::class, 'store'])->name('hr.tasks.store')->whereNumber('member');
        Route::put('/hr/tasks/{employeeTask}', [ChecklistController::class, 'update'])->name('hr.tasks.update')->whereNumber('employeeTask');
        Route::delete('/hr/tasks/{employeeTask}', [ChecklistController::class, 'destroy'])->name('hr.tasks.destroy')->whereNumber('employeeTask');
        Route::put('/hr/checklist-templates', [ChecklistController::class, 'saveTemplates'])->name('hr.checklists.templates');
        Route::delete('/hr/documents/{employeeDocument}', [HrController::class, 'destroyDocument'])->name('hr.documents.destroy')->whereNumber('employeeDocument');

        // Each further People module keeps its routes in a file of its own under routes/hr, inside this signed-in staff group.
        foreach (glob(__DIR__.'/hr/*.php') ?: [] as $hrRouteFile) {
            require $hrRouteFile;
        }
    });
});
