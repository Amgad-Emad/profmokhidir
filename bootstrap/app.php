<?php

use App\Constants\Analytics;
use App\Constants\Locales;
use App\Constants\ThemeSettings;
use App\Http\Middleware\EnablePreview;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureCommunityMember;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Responses\LoginResponse;
use App\Services\AuthenticationService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only requests for the site's own host (exactly the APP_URL host, not its subdomains) are
        // served; any other Host header is refused, so it never reaches a link, a redirect or an
        // email. www and the old host are redirected by public/.htaccess before Laravel runs. With
        // no host in APP_URL there is nothing to compare, so the check is off, as with Laravel's
        // own default. Laravel skips the check in the local environment and in tests.
        // AppServiceProvider also builds every absolute URL from APP_URL.
        $middleware->trustHosts(at: function (): array {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST);

            return is_string($host) && $host !== '' ? ['^'.preg_quote($host, '/').'$'] : [];
        }, subdomains: false);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            EnsureCommunityMember::ALIAS => EnsureCommunityMember::class,
            EnsureAccountIsActive::ALIAS => EnsureAccountIsActive::class,
        ]);

        // The theme cookie stays plain so the inline head script can read it before the first paint.
        // So is the language choice, which the switcher and the Arabic suggestion read too.
        $middleware->encryptCookies(except: [ThemeSettings::COOKIE, Locales::COOKIE, Locales::SUGGESTION_COOKIE]);

        // Analytics beacons come from sendBeacon, which cannot carry a CSRF token; they change nothing a visitor owns.
        $middleware->validateCsrfTokens(except: [ltrim(Analytics::COLLECT_PATH, '/')]);

        // Signed preview links show a draft on its public page; global so it runs before any page service is built.
        $middleware->prepend(EnablePreview::class);

        // The language: first by the address prefix (so a 404 under /ar is in Arabic), then, once a
        // route has matched, by the route itself or the saved choice (App\Services\LocaleService).
        $middleware->prepend(SetLocale::class.':'.SetLocale::PATH_MODE);
        $middleware->web(append: [SetLocale::class]);

        // Deactivated accounts are signed out on their next request, whatever the page.
        $middleware->web(append: [EnsureAccountIsActive::class]);

        // Security headers (App\Constants\SecurityHeaders) on every response. Global rather than in
        // the web group so the 404 for an address no route matches carries them too; a header a
        // response already set (the document streams) is kept.
        $middleware->append(SecurityHeaders::class);

        // Signed-in users who open a guest page (sign in, reset password) go where they belong.
        $middleware->redirectUsersTo(fn (Request $request): string => LoginResponse::destinationFor($request->user(), app(AuthenticationService::class)));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
