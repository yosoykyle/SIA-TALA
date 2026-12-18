<?php

use App\Http\Middleware\EnsureEnrollmentEditWindowOpen;
use App\Http\Middleware\RedirectGraduatedApplicantToStudentHub;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$resolveTrustedProxies = static function (mixed $raw): array|string|null {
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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (): string => route('public.sign-in'));

        $middleware->append(SecurityHeaders::class);

        $middleware->trustProxies(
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
    ->booting(function (Application $app) use ($resolveTrustedProxies): void {
        $trustedProxies = $resolveTrustedProxies($app->make('config')->get('app.trusted_proxies'));

        TrustProxies::at($trustedProxies ?? []);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (NotFoundHttpException $exception, Request $request): ?Response {
            if ($request->expectsJson() || $request->hasSession()) {
                return null;
            }

            $sessionCookie = (string) config('session.cookie');

            if ($sessionCookie === '' || ! $request->cookies->has($sessionCookie)) {
                return null;
            }

            try {
                /** @var Response $response */
                $response = app(Pipeline::class)
                    ->send($request)
                    ->through([
                        EncryptCookies::class,
                        StartSession::class,
                    ])
                    ->then(static fn (): Response => response()->view(
                        'errors.404',
                        ['exception' => $exception],
                        404,
                    ));

                return $response;
            } catch (Throwable) {
                return null;
            }
        });
    })->create();
