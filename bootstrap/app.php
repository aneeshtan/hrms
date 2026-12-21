<?php

use App\Demo\HrmsDemo;
use App\Hr\Integrations\ApiErrors;
use App\Http\Middleware\AuthenticateHrApiClient;
use App\Http\Middleware\AuthenticateHrLink;
use App\Http\Middleware\AuthenticateMachineToken;
use App\Http\Middleware\EnsureHrSectionOn;
use App\Http\Middleware\EnsureStaffSession;
use App\Http\Middleware\HrmsDemoGate;
use App\Http\Middleware\ReadsPlainMoneyAmounts;
use App\Http\Middleware\RequireHrApiScope;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SeparatePublicDomain;
use App\Http\Middleware\ShapeHrApiResponses;
use App\Mail\MailSendLog;
use App\Mail\SystemErrorAlerts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Runs first: a staff page asked for on the public domain is not found before a session is started for it.
        $middleware->web(prepend: [SeparatePublicDomain::class], append: [SecurityHeaders::class, HrmsDemoGate::class]);
        $middleware->validateCsrfTokens(except: [
            'api/hr/attendance-imports',
            // The HR API authenticates every call by its own hashed Bearer token (AuthenticateHrApiClient).
            'api/hr/v1/*',
            // Linked installs sign every call with their shared secret, or pair with a one-time invitation (AuthenticateHrLink).
            'api/hr/link/v1/*',
        ]);
        $middleware->alias([
            'staff' => EnsureStaffSession::class,
            'machine.token' => AuthenticateMachineToken::class,
            'hr.api' => AuthenticateHrApiClient::class,
            'hr.api.scope' => RequireHrApiScope::class,
            'hr.api.shape' => ShapeHrApiResponses::class,
            'hr.link' => AuthenticateHrLink::class,
            'hr.section' => EnsureHrSectionOn::class,
            'hr.money' => ReadsPlainMoneyAmounts::class,
        ]);
        // In the HRMS demo a visitor chooses who to sign in as instead of typing a password.
        $middleware->redirectGuestsTo(fn () => route(HrmsDemo::active() ? 'demo.hrms.enter' : 'login'));
        $middleware->redirectUsersTo(fn () => route('hr.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Administrators hear about errors the app could not handle; the error is still logged as usual.
        $exceptions->report(function (Throwable $exception): void {
            app(SystemErrorAlerts::class)->send($exception);
        });

        // An email the mail server refused is marked failed in the send log, with the server's answer.
        $exceptions->report(function (TransportExceptionInterface $exception): void {
            app(MailSendLog::class)->failed($exception);
        });

        // The HR API answers an address it does not have, or a method it does not take, in its own error shape.
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            return $request->is('api/hr/v1', 'api/hr/v1/*', 'api/hr/link/v1/*')
                ? ApiErrors::response($exception->getStatusCode())->withHeaders($exception->getHeaders())
                : null;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
