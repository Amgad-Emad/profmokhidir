<?php

namespace Tests\Feature\Security;

use App\Constants\Disks;
use App\Constants\DocumentViewer;
use App\Constants\SecurityHeaders;
use App\Http\Middleware\SecurityHeaders as SecurityHeadersMiddleware;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every response carries the site-wide security headers (pen test: no security headers on
 * HTML pages, PHP version disclosed): pages, admin screens, error pages and redirects alike.
 * A response that sets its own (the document streams) keeps them, and HSTS is sent only
 * over HTTPS in production.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    /** What the document reader's own fetch sends. */
    private const array READER = ['Sec-Fetch-Dest' => 'empty', 'X-Document-Reader' => '1'];

    private function assertSecurityHeaders(TestResponse $response, string $where): void
    {
        foreach (SecurityHeaders::defaults() as $name => $value) {
            $this->assertSame($value, $response->headers->get($name), $where.': '.$name);
        }

        $this->assertFalse($response->headers->has(SecurityHeaders::POWERED_BY), $where.': X-Powered-By');
        $this->assertFalse($response->headers->has(SecurityHeaders::STRICT_TRANSPORT_SECURITY), $where.': HSTS outside production');
    }

    #[Test]
    public function the_header_values_are_the_agreed_ones(): void
    {
        $this->assertSame([
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'",
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ], SecurityHeaders::defaults());

        // No script or style policy yet: Alpine evaluates expressions and the layouts have inline scripts.
        $this->assertStringNotContainsString('script-src', SecurityHeaders::CSP);
        $this->assertStringNotContainsString('style-src', SecurityHeaders::CSP);
        $this->assertStringNotContainsString('default-src', SecurityHeaders::CSP);

        // The video players keep fullscreen and autoplay.
        $this->assertStringNotContainsString('fullscreen', SecurityHeaders::PERMISSIONS);
        $this->assertStringNotContainsString('autoplay', SecurityHeaders::PERMISSIONS);
    }

    #[Test]
    public function the_middleware_is_global_so_unmatched_addresses_carry_the_headers_too(): void
    {
        $this->assertContains(SecurityHeadersMiddleware::class, app(Kernel::class)->getGlobalMiddleware());
    }

    #[Test]
    public function public_pages_in_both_languages_carry_the_headers(): void
    {
        $this->assertSecurityHeaders($this->get(route('home'))->assertOk(), 'home');
        $this->assertSecurityHeaders($this->get('/ar')->assertOk(), '/ar');
        app()->setLocale('en');
    }

    #[Test]
    public function admin_pages_carry_the_headers(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk();

        $this->assertSecurityHeaders($response, 'dashboard');
    }

    #[Test]
    public function error_pages_carry_the_headers(): void
    {
        $this->assertSecurityHeaders($this->get('/no-such-page-anywhere')->assertNotFound(), 'unmatched 404');
        $this->assertSecurityHeaders($this->get('/ar/no-such-page-anywhere')->assertNotFound(), 'Arabic unmatched 404');
        app()->setLocale('en');

        $this->assertSecurityHeaders($this->get('/publications/no-such-paper/read')->assertNotFound(), 'abort(404)');
        app()->setLocale('en');
    }

    #[Test]
    public function redirects_carry_the_headers(): void
    {
        $this->assertSecurityHeaders($this->get(route('admin.dashboard'))->assertRedirect(route('login')), 'guest to login');
        $this->assertSecurityHeaders($this->get('/language/ar')->assertRedirect(), 'language switch');
        app()->setLocale('en');
    }

    #[Test]
    public function the_document_stream_keeps_its_own_stricter_headers(): void
    {
        Storage::fake(Disks::PUBLIC);
        Storage::fake(Disks::PRIVATE);
        Publication::factory()->published()->viewOnly()->withPdf()->create(['slug' => 'sorghum-under-drought']);

        $page = $this->get('/publications/sorghum-under-drought/read')->assertOk();
        $this->assertSecurityHeaders($page, 'reader page');

        preg_match('/documentReader\(JSON\.parse\(\'(.*?)\'\)/', html_entity_decode($page->getContent(), ENT_QUOTES | ENT_HTML5), $match);
        $stream = json_decode(json_decode('"'.$match[1].'"'), true)['url'];
        $cookie = (string) $page->getCookie(config('session.cookie'))->getValue();

        $response = $this->withCookie(config('session.cookie'), $cookie)->get($stream, self::READER)->assertOk();
        $own = DocumentViewer::streamHeaders();

        $this->assertSame($own['Content-Security-Policy'], $response->headers->get('Content-Security-Policy'));
        $this->assertSame($own['Referrer-Policy'], $response->headers->get('Referrer-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(SecurityHeaders::SAME_ORIGIN, $response->headers->get('X-Frame-Options'));
        $this->assertStringStartsWith('%PDF-', $response->streamedContent());
    }

    #[Test]
    public function a_downloadable_file_keeps_its_own_headers(): void
    {
        Storage::fake(Disks::PUBLIC);
        Storage::fake(Disks::PRIVATE);
        $publication = Publication::factory()->published()->downloadable()->withPdf()->create(['slug' => 'field-guide']);

        $response = $this->get(route(DocumentViewer::PUBLICATION_DOWNLOAD_ROUTE, ['publication' => $publication->getKey()]))->assertOk()->assertDownload();

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        $this->assertSame(SecurityHeaders::CSP, $response->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function hsts_is_sent_only_over_https_in_production(): void
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        // Outside production: never, even over HTTPS.
        $this->assertFalse($this->get('https://'.$host.'/')->assertOk()->headers->has(SecurityHeaders::STRICT_TRANSPORT_SECURITY));
        app()->setLocale('en');

        $this->app['env'] = 'production';

        try {
            $secure = $this->get('https://'.$host.'/')->assertOk();
            $this->assertSame(SecurityHeaders::HSTS, $secure->headers->get(SecurityHeaders::STRICT_TRANSPORT_SECURITY));
            app()->setLocale('en');

            $plain = $this->get('http://'.$host.'/')->assertOk();
            $this->assertFalse($plain->headers->has(SecurityHeaders::STRICT_TRANSPORT_SECURITY));
            $this->assertSame(SecurityHeaders::NOSNIFF, $plain->headers->get(SecurityHeaders::CONTENT_TYPE_OPTIONS));
        } finally {
            $this->app['env'] = 'testing';
            app()->setLocale('en');
        }
    }
}
