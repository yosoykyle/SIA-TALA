<?php

use App\Http\Middleware\EnsureEnrollmentEditWindowOpen;
use App\Http\Middleware\RedirectGraduatedApplicantToStudentHub;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (): string => route('public.sign-in'));

        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        $middleware->alias([
            'enrollment.edit.window' => EnsureEnrollmentEditWindowOpen::class,
        ]);

        // #94: a signed-in Applicant who became a Student is redirected to the Student Hub before panel authentication can answer 403.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: RedirectGraduatedApplicantToStudentHub::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
