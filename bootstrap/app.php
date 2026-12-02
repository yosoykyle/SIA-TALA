<?php

use App\Http\Middleware\EnsureEnrollmentEditWindowOpen;
use App\Http\Middleware\RedirectGraduatedApplicantToStudentHub;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

$resolveTrustedProxies = static function (): array|string|null {
    $raw = env('TRUSTED_PROXIES');

    if (! is_string($raw)) {
        return null;
    }

    $trimmed = trim($raw);

    if ($trimmed === '') {
        return null;
    }

    if ($trimmed === '*') {
        return '*';
    }

    $proxies = array_values(array_filter(
        array_map('trim', explode(',', $trimmed)),
        static fn (string $proxy): bool => $proxy !== '',
    ));

    return $proxies === [] ? null : $proxies;
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($resolveTrustedProxies): void {
        $middleware->redirectGuestsTo(fn (): string => route('public.sign-in'));

        $middleware->append(SecurityHeaders::class);

        $middleware->trustProxies(
            at: $resolveTrustedProxies(),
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
    ->booting(function () use ($resolveTrustedProxies): void {
        if (($trustedProxies = $resolveTrustedProxies()) !== null) {
            TrustProxies::at($trustedProxies);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
