<?php

namespace Tests\Feature\Documents;

use App\Constants\Disks;
use App\Constants\DocumentDelivery;
use App\Constants\DocumentViewer;
use App\Constants\Sections;
use App\Constants\TeachingAccess;
use App\Models\Publication;
use App\Models\TeachingMaterial;
use App\Models\User;
use App\Services\SectionVisibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Publications and teaching materials whose file is read on the site only:
 * the listing links to a reader page, never to the file; the reader page
 * holds a short-lived stream address bound to the visit; the stream is
 * refused unsigned, expired, from another visit or opened as a page; files
 * live on the private disk; downloads remain for files offered as downloads.
 */
class ViewOnlyDocumentsTest extends TestCase
{
    use RefreshDatabase;

    /** What the reader's own fetch sends. */
    private const array READER = ['Sec-Fetch-Dest' => 'empty', 'X-Document-Reader' => '1'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        Storage::fake(Disks::PRIVATE);
    }

    #[Test]
    public function a_view_only_publication_links_to_its_reader_and_never_to_the_file(): void
    {
        $publication = Publication::factory()->published()->viewOnly()->withPdf('Full text')->create(['title' => 'Sorghum under drought', 'slug' => 'sorghum-under-drought']);
        $file = $publication->refresh()->file();

        $this->assertSame(Disks::PRIVATE, $file->disk);

        foreach (['' => 'Read on this site', '/ar' => __('Read on this site', [], 'ar')] as $prefix => $label) {
            $html = $this->get($prefix.'/publications')->assertOk()->getContent();

            $this->assertStringContainsString('href="'.url($prefix.'/publications/sorghum-under-drought/read').'"', $html);
            $this->assertStringContainsString($label.' · PDF', $html);
            $this->assertStringNotContainsString('/storage/', $html);
            $this->assertStringNotContainsString($file->file_name, $html);
            $this->assertStringNotContainsString('/publications/'.$publication->getKey().'/file', $html);
        }
    }

    #[Test]
    public function the_reader_page_holds_a_stream_for_this_visit_only_and_is_never_cached(): void
    {
        Publication::factory()->published()->viewOnly()->withPdf()->create(['title' => 'Sorghum under drought', 'slug' => 'sorghum-under-drought']);

        foreach (['/publications/sorghum-under-drought/read', '/ar/publications/sorghum-under-drought/read'] as $url) {
            $page = $this->get($url)->assertOk()->assertSee('data-document-reader', false)->assertSee('document-reader__print-notice', false);

            $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('livewire', strtolower($page->getContent()), 'Public pages never load Livewire');
        }

        [$stream, $cookie] = $this->openReader('/publications/sorghum-under-drought/read');

        $response = $this->withCookie(config('session.cookie'), $cookie)->get($stream, self::READER)->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('inline', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        $this->assertStringStartsWith('%PDF-', $response->streamedContent());
    }

    #[Test]
    public function the_stream_is_refused_unsigned_expired_from_another_visit_or_opened_as_a_page(): void
    {
        $publication = Publication::factory()->published()->viewOnly()->withPdf()->create(['slug' => 'sorghum-under-drought']);
        [$stream, $cookie] = $this->openReader('/publications/sorghum-under-drought/read');

        // Opened as a page (or framed), where the browser's viewer would offer Download and Print.
        foreach (['document', 'iframe', 'embed', 'object'] as $destination) {
            $this->withCookie(config('session.cookie'), $cookie)->get($stream, [...self::READER, 'Sec-Fetch-Dest' => $destination])->assertForbidden();
        }

        // Opened as a page in a browser that sends no fetch metadata: no reader header, refused.
        $this->withCookie(config('session.cookie'), $cookie)->get($stream)->assertForbidden();

        // Without its signature.
        $this->withCookie(config('session.cookie'), $cookie)->get(route(DocumentViewer::PUBLICATION_STREAM_ROUTE, ['publication' => $publication->getKey()]))->assertForbidden();

        // From another visit, with the same address.
        $this->withCookie(config('session.cookie'), 'another-visit')->get($stream, self::READER)->assertForbidden();

        // After it expires.
        $this->travel(DocumentViewer::STREAM_URL_MINUTES + 1)->minutes();
        $this->withCookie(config('session.cookie'), $cookie)->get($stream, self::READER)->assertForbidden();
    }

    #[Test]
    public function a_downloadable_publication_downloads_through_the_checked_route_and_has_no_reader(): void
    {
        $publication = Publication::factory()->published()->downloadable()->withPdf()->create(['slug' => 'field-guide']);
        $download = route(DocumentViewer::PUBLICATION_DOWNLOAD_ROUTE, ['publication' => $publication->getKey()]);

        $this->get('/publications')->assertOk()->assertSee('href="'.$download.'"', false)->assertDontSee('/storage/', false);
        $this->get($download)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload();
        $this->get('/publications/field-guide/read')->assertNotFound();
    }

    #[Test]
    public function a_view_only_file_is_never_downloaded_and_a_draft_is_read_by_staff_only(): void
    {
        $published = Publication::factory()->published()->viewOnly()->withPdf()->create(['slug' => 'published-paper']);
        $draft = Publication::factory()->draft()->viewOnly()->withPdf()->create(['slug' => 'draft-paper']);

        $this->get(route(DocumentViewer::PUBLICATION_DOWNLOAD_ROUTE, ['publication' => $published->getKey()]))->assertForbidden();

        $this->get('/publications/draft-paper/read')->assertNotFound();
        $this->assertFalse(User::factory()->member()->create()->can('read', $draft));
        $this->actingAs(User::factory()->admin()->create())->get('/publications/draft-paper/read')->assertOk();
    }

    #[Test]
    public function a_view_only_teaching_material_is_read_by_who_may_open_it(): void
    {
        $public = TeachingMaterial::factory()->published()->viewOnly()->withPdf()->course('AGR 301')->create(['title' => 'Open notes']);
        $members = TeachingMaterial::factory()->published()->viewOnly()->withPdf()->course('AGR 301')->create(['title' => 'Member notes', 'access' => TeachingAccess::Members]);

        $this->assertSame(Disks::PRIVATE, $public->refresh()->file()->disk);

        $html = $this->get('/teaching')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.url('/teaching/'.$public->getKey().'/read').'"', $html);
        $this->assertStringNotContainsString('/teaching/'.$members->getKey().'/read', $html);
        $this->assertStringContainsString('Join the community', $html);
        $this->assertStringNotContainsString('/storage/', $html);

        $this->get('/teaching/'.$public->getKey().'/read')->assertOk();
        $this->get('/teaching/'.$members->getKey().'/read')->assertForbidden();
        $this->get(route('teaching.download', ['material' => $public->getKey()]))->assertForbidden();

        $member = User::factory()->member()->create();
        $this->actingAs($member)->get('/teaching')->assertSee('/teaching/'.$members->getKey().'/read', false);
        $this->actingAs($member)->get('/ar/teaching/'.$members->getKey().'/read')->assertOk()->assertSee('data-document-reader', false);
    }

    #[Test]
    public function a_hidden_section_hides_its_readers_and_streams_too(): void
    {
        $publication = Publication::factory()->published()->viewOnly()->withPdf()->create(['slug' => 'sorghum-under-drought']);
        [$stream, $cookie] = $this->openReader('/publications/sorghum-under-drought/read');

        app(SectionVisibilityService::class)->hide([Sections::PUBLICATIONS]);

        $this->get('/publications/sorghum-under-drought/read')->assertNotFound();
        $this->withCookie(config('session.cookie'), $cookie)->get($stream, self::READER)->assertNotFound();
        $this->assertSame(DocumentDelivery::ViewOnly, $publication->delivery);
    }

    #[Test]
    public function robots_keep_crawlers_off_the_streams(): void
    {
        $robots = $this->get('/robots.txt')->assertOk()->getContent();

        $this->assertStringContainsString('/publications/*/stream', $robots);
        $this->assertStringContainsString('/teaching/*/stream', $robots);
    }

    /**
     * Open a reader page as a visitor would: the stream address it holds, and the session cookie it set.
     *
     * @return array{0: string, 1: string}
     */
    private function openReader(string $url): array
    {
        $page = $this->get($url)->assertOk();

        return [$this->streamUrlIn($page), (string) $page->getCookie(config('session.cookie'))->getValue()];
    }

    private function streamUrlIn(TestResponse $page): string
    {
        preg_match('/documentReader\(JSON\.parse\(\'(.*?)\'\)/', html_entity_decode($page->getContent(), ENT_QUOTES | ENT_HTML5), $match);
        $config = json_decode(json_decode('"'.$match[1].'"'), true);

        return $config['url'];
    }
}
