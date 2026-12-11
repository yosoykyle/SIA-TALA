<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Facade;
use Tests\TestCase;

class SecurityHeadersAndTrustedProxiesTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        parent::tearDown();
    }

    public function test_public_and_auth_routes_include_baseline_security_headers(): void
    {
        foreach (['/', '/sign-in', '/admin/login'] as $uri) {
            $response = $this->get($uri);

            $response->assertOk();
            $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
            $response->assertHeaderMissing('Strict-Transport-Security');

            $csp = (string) $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("default-src 'self'", $csp);
            $this->assertStringContainsString("frame-ancestors 'self'", $csp);
            $this->assertStringContainsString("object-src 'none'", $csp);
            $this->assertStringContainsString("frame-src 'self' https://www.google.com https://maps.google.com", $csp);
            $this->assertStringContainsString("worker-src 'self' blob:", $csp);
        }
    }

    public function test_application_status_preserves_stricter_referrer_policy(): void
    {
        $response = $this->get('/application-status');

        $response->assertOk();
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    public function test_hsts_header_is_sent_only_for_secure_production_requests(): void
    {
        $this->get('https://localhost/')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->get('http://localhost/')
                ->assertOk()
                ->assertHeaderMissing('Strict-Transport-Security');

            $this->get('https://localhost/')
                ->assertOk()
                ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_unconfigured_trusted_proxies_ignores_spoofed_forwarded_headers(): void
    {
        TrustProxies::flushState();
        $this->bootFreshApplicationWithTrustedProxies(null);

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.10',
        ])->withHeaders([
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->get('http://localhost/');

        $response->assertOk();
        $this->assertSame('198.51.100.10', request()->ip());
        $this->assertFalse(request()->isSecure());
    }

    public function test_configured_trusted_proxies_list_trusts_only_configured_ips(): void
    {
        TrustProxies::flushState();
        $this->bootFreshApplicationWithTrustedProxies('127.0.0.1, 10.0.0.0/8');

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withHeaders([
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->get('http://localhost/')->assertOk();

        $this->assertSame('203.0.113.50', request()->ip());
        $this->assertTrue(request()->isSecure());

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.10',
        ])->withHeaders([
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->get('http://localhost/')->assertOk();

        $this->assertSame('198.51.100.10', request()->ip());
        $this->assertFalse(request()->isSecure());
    }

    public function test_explicit_wildcard_trusted_proxies_opt_in_is_supported(): void
    {
        TrustProxies::flushState();
        $this->bootFreshApplicationWithTrustedProxies('*');

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.10',
        ])->withHeaders([
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->get('http://localhost/')->assertOk();

        $this->assertSame('203.0.113.50', request()->ip());
        $this->assertTrue(request()->isSecure());
    }

    public function test_trusted_proxies_config_value_survives_when_env_is_unavailable_after_config_cache(): void
    {
        $config = require base_path('config/app.php');
        $this->assertArrayHasKey('trusted_proxies', $config);

        TrustProxies::flushState();
        $previousEnv = $_ENV['TRUSTED_PROXIES'] ?? null;
        $previousServer = $_SERVER['TRUSTED_PROXIES'] ?? null;
        $previousGetenv = getenv('TRUSTED_PROXIES');

        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
        putenv('TRUSTED_PROXIES');

        try {
            $freshApp = require base_path('bootstrap/app.php');
            $freshApp->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
                $app['config']->set('app.trusted_proxies', '127.0.0.1');
            });
            $freshApp->make(ConsoleKernel::class)->bootstrap();
            $freshApp->make(HttpKernel::class);
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            Facade::clearResolvedInstances();

            if ($previousEnv !== null) {
                $_ENV['TRUSTED_PROXIES'] = $previousEnv;
            }
            if ($previousServer !== null) {
                $_SERVER['TRUSTED_PROXIES'] = $previousServer;
            }
            if ($previousGetenv !== false) {
                putenv('TRUSTED_PROXIES='.$previousGetenv);
            }
        }

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withHeaders([
            'X-Forwarded-For' => '203.0.113.77',
            'X-Forwarded-Proto' => 'https',
        ])->get('http://localhost/')->assertOk();

        $this->assertSame('203.0.113.77', request()->ip());
        $this->assertTrue(request()->isSecure());
    }

    public function test_unconfigured_boot_clears_stale_static_trusted_proxies_without_manual_flush(): void
    {
        TrustProxies::flushState();
        $this->bootFreshApplicationWithTrustedProxies('127.0.0.1');

        // Deliberately skip TrustProxies::flushState() before rebooting with null TRUSTED_PROXIES.
        $this->bootFreshApplicationWithTrustedProxies(null);

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
        ])->withHeaders([
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->get('http://localhost/')->assertOk();

        $this->assertSame('127.0.0.1', request()->ip());
        $this->assertFalse(request()->isSecure());
    }

    public function test_mark_late_grade_rosters_command_is_scheduled_without_overlapping(): void
    {
        $schedule = app(Schedule::class);

        $event = collect($schedule->events())->first(
            static fn (Event $scheduledEvent): bool => is_string($scheduledEvent->command)
                && str_contains($scheduledEvent->command, 'grades:mark-late-rosters'),
        );

        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function bootFreshApplicationWithTrustedProxies(?string $trustedProxies): void
    {
        $previousEnv = $_ENV['TRUSTED_PROXIES'] ?? null;
        $previousServer = $_SERVER['TRUSTED_PROXIES'] ?? null;
        $previousGetenv = getenv('TRUSTED_PROXIES');

        if ($trustedProxies === null) {
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
            putenv('TRUSTED_PROXIES');
        } else {
            $_ENV['TRUSTED_PROXIES'] = $trustedProxies;
            $_SERVER['TRUSTED_PROXIES'] = $trustedProxies;
            putenv('TRUSTED_PROXIES='.$trustedProxies);
        }

        // Reset Dotenv's static repository cache so each simulated boot behaves like a fresh PHP process
        // even when .env defines an empty TRUSTED_PROXIES= entry.
        Env::enablePutenv();

        try {
            $freshApp = require base_path('bootstrap/app.php');
            $freshApp->make(ConsoleKernel::class)->bootstrap();
            $freshApp->make(HttpKernel::class);
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            Facade::clearResolvedInstances();

            if ($previousEnv === null) {
                unset($_ENV['TRUSTED_PROXIES']);
            } else {
                $_ENV['TRUSTED_PROXIES'] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $previousServer;
            }

            if ($previousGetenv === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES='.$previousGetenv);
            }

            Env::enablePutenv();
        }
    }
}
