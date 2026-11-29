<?php

namespace Tests\Feature\Media;

use App\Constants\ContentTypes;
use App\Constants\Disks;
use App\Constants\Locales;
use App\Constants\MediaConversions;
use App\Constants\MediaProperties;
use App\Constants\PageDefinitions\HomeBlocks;
use App\Constants\Pages;
use App\Constants\WithheldMedia;
use App\Models\Album;
use App\Models\Media;
use App\Models\Publication;
use App\Models\Video;
use App\Services\AlbumService;
use App\Services\MediaService;
use App\Services\PageService;
use App\Services\PreviewService;
use App\Services\PublicationService;
use App\Services\VideoService;
use App\Support\PlaceholderImage;
use App\Support\ResponsiveImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\MediaLibrary\Conversions\Jobs\PerformConversionsJob;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * The pictures and video files of drafts and trashed records are kept on the withheld disk, out
 * of reach of any /storage address, and reach the admin screens and signed previews through
 * short-lived signed links only. Publishing or restoring moves them back, keeping their ids.
 */
class WithheldMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
    }

    #[Test]
    public function a_draft_albums_photo_is_kept_off_the_public_disk_and_served_only_through_its_signed_address(): void
    {
        $album = Album::factory()->draft()->create();
        $photo = $this->photo($album);

        $this->assertSame(Disks::WITHHELD, $photo->disk);
        $this->assertSame(Disks::WITHHELD, $photo->conversions_disk);
        Storage::disk(Disks::PUBLIC)->assertMissing($photo->id.'/'.$photo->file_name);
        $this->assertSame([], Storage::disk(Disks::PUBLIC)->allFiles());
        Storage::disk(Disks::WITHHELD)->assertExists($photo->id.'/'.$photo->file_name);
        $this->get('/storage/'.$photo->id.'/'.$photo->file_name)->assertNotFound();

        $url = $photo->getUrl();
        $this->assertStringStartsWith(WithheldMedia::PATH.'/'.$photo->id.'/'.$photo->file_name.'?', $url);
        $this->assertStringNotContainsString('/storage/', $url);

        $response = $this->get($url)->assertOk();
        $this->assertSame($photo->mime_type, $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        $this->assertSame(Storage::disk(Disks::WITHHELD)->get($photo->id.'/'.$photo->file_name), $this->body($response));

        // A conversion is served the same way, as WebP.
        $small = $this->get($photo->getUrl(MediaConversions::SMALL))->assertOk();
        $this->assertSame('image/webp', $small->headers->get('Content-Type'));
    }

    #[Test]
    public function every_srcset_candidate_of_a_withheld_photo_is_a_working_signed_address(): void
    {
        $photo = $this->photo(Album::factory()->draft()->create());
        $srcset = (string) ResponsiveImage::srcset($photo);
        $candidates = array_map(fn (string $candidate): string => explode(' ', trim($candidate))[0], explode(', ', $srcset));

        $this->assertCount(count(MediaConversions::widths()), $candidates);

        foreach ([...$candidates, ResponsiveImage::largestUrl($photo)] as $url) {
            $this->assertStringStartsWith(WithheldMedia::PATH.'/'.$photo->id.'/conversions/', $url);
            $this->get($url)->assertOk();
        }
    }

    #[Test]
    public function a_tampered_or_expired_signature_is_refused(): void
    {
        $photo = $this->photo(Album::factory()->draft()->create());
        $other = $this->photo(Album::factory()->draft()->create());
        $url = $photo->getUrl();

        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
        $this->get((string) preg_replace('/signature=[^&]+/', 'signature=', $url))->assertForbidden();
        $this->get((string) strtok($url, '?'))->assertForbidden();
        $this->get(str_replace('/'.$photo->id.'/', '/'.$other->id.'/', $url))->assertForbidden();
        $this->get(str_replace($photo->file_name, 'conversions/'.pathinfo($photo->file_name, PATHINFO_FILENAME).'-w480.webp', $url))->assertForbidden();
        $this->get((string) preg_replace('/expires=\d+/', 'expires=9999999999', $url))->assertForbidden();

        $this->travel(WithheldMedia::URL_TTL_MINUTES + WithheldMedia::URL_STEP_MINUTES + 1)->minutes();
        $this->get($url)->assertForbidden();
    }

    #[Test]
    public function publishing_moves_the_photo_back_to_the_public_disk_with_the_same_id_and_the_page_shows_it(): void
    {
        $album = Album::factory()->draft()->create();
        $photo = $this->photo($album);
        $id = $photo->id;

        app(AlbumService::class)->publish($album);

        $photo = Media::query()->findOrFail($id);
        $this->assertSame(Disks::PUBLIC, $photo->disk);
        $this->assertSame(Disks::PUBLIC, $photo->conversions_disk);
        Storage::disk(Disks::PUBLIC)->assertExists($id.'/'.$photo->file_name);
        Storage::disk(Disks::PUBLIC)->assertExists($id.'/conversions/'.pathinfo($photo->file_name, PATHINFO_FILENAME).'-w480.webp');
        Storage::disk(Disks::WITHHELD)->assertMissing($id.'/'.$photo->file_name);
        $this->assertStringContainsString('/storage/'.$id.'/', $photo->getUrl());

        $this->get(route('pictures.show', $album->slug))
            ->assertOk()
            ->assertSee('/storage/'.$id.'/conversions/', false)
            ->assertDontSee(WithheldMedia::PATH, false);
        app()->setLocale(Locales::EN);

        // Back to draft: withheld again, same id.
        app(AlbumService::class)->unpublish($album->fresh());
        $this->assertSame(Disks::WITHHELD, Media::query()->findOrFail($id)->disk);
        Storage::disk(Disks::PUBLIC)->assertMissing($id.'/'.$photo->file_name);
    }

    #[Test]
    public function a_signed_preview_of_a_draft_album_shows_its_photos_and_a_guest_cannot_open_the_page_without_it(): void
    {
        $album = Album::factory()->draft()->create();
        $photo = $this->photo($album);

        $this->get(route('pictures.show', $album->slug))->assertNotFound();
        app()->setLocale(Locales::EN);

        $preview = (string) app(PreviewService::class)->url(ContentTypes::ALBUM, $album);
        $html = (string) $this->get($preview)->assertOk()->getContent();
        app()->setLocale(Locales::EN);

        $this->assertStringContainsString(WithheldMedia::PATH.'/'.$photo->id.'/conversions/', $html);
        $this->assertStringNotContainsString('/storage/'.$photo->id.'/', $html);
        $this->get($this->firstSource($html, $photo))->assertOk();
    }

    #[Test]
    public function trashing_a_published_album_withholds_its_photos_and_restoring_brings_them_back(): void
    {
        $album = Album::factory()->published()->create();
        $photo = $this->photo($album);
        $this->assertSame(Disks::PUBLIC, $photo->disk);

        $service = app(AlbumService::class);
        $service->delete($album);

        $this->assertSame(Disks::WITHHELD, $photo->fresh()->disk);
        Storage::disk(Disks::PUBLIC)->assertMissing($photo->id.'/'.$photo->file_name);
        Storage::disk(Disks::WITHHELD)->assertExists($photo->id.'/'.$photo->file_name);

        $service->restore($album->id);

        $this->assertSame(Disks::PUBLIC, $photo->fresh()->disk);
        Storage::disk(Disks::PUBLIC)->assertExists($photo->id.'/'.$photo->file_name);
        Storage::disk(Disks::WITHHELD)->assertMissing($photo->id.'/'.$photo->file_name);

        // Deleting it for good removes the files wherever they are.
        $service->delete($album->fresh());
        $service->forceDelete($album->id);
        $this->assertNull(Media::query()->find($photo->id));
        Storage::disk(Disks::WITHHELD)->assertMissing($photo->id.'/'.$photo->file_name);
    }

    #[Test]
    public function a_home_chapter_and_milestone_naming_a_withheld_photo_still_show_it(): void
    {
        $chapterPhoto = $this->photo(Album::factory()->draft()->create());
        $medalPhoto = $this->photo(Album::factory()->draft()->create());

        $pages = app(PageService::class);
        $pages->install();
        $pages->publishBlocks($pages->findByKey(Pages::HOME), [
            HomeBlocks::CHAPTER_ITEMS => [[
                'years' => '1980–1989',
                'media_id' => $chapterPhoto->id,
                'alt_text' => 'The chapter photo',
                'm1_year' => '1986',
                'm1_title' => 'University Medal',
                'm1_media_id' => $medalPhoto->id,
            ]],
        ]);

        $html = (string) $this->get('/')->assertOk()->getContent();
        app()->setLocale(Locales::EN);

        foreach ([$chapterPhoto, $medalPhoto] as $photo) {
            $this->assertStringNotContainsString('/storage/'.$photo->id.'/', $html);
            $this->get($this->firstSource($html, $photo))->assertOk();
        }
    }

    #[Test]
    public function a_draft_videos_file_answers_range_requests_through_its_signed_address(): void
    {
        $video = Video::factory()->draft()->create();
        $bytes = str_repeat('0123456789', 100);
        $path = sys_get_temp_dir().'/withheld-clip-'.uniqid().'.mp4';
        file_put_contents($path, $bytes);

        $file = app(VideoService::class)->setVideoFile($video, $path)->fresh();
        $this->assertSame(Disks::WITHHELD, $file->disk);
        Storage::disk(Disks::PUBLIC)->assertMissing($file->id.'/'.$file->file_name);

        $url = $file->getUrl();
        $whole = $this->get($url)->assertOk();
        $this->assertSame('bytes', $whole->headers->get('Accept-Ranges'));
        $this->assertSame($bytes, $this->body($whole));

        $part = $this->get($url, ['Range' => 'bytes=10-19'])->assertStatus(206);
        $this->assertSame('bytes 10-19/1000', $part->headers->get('Content-Range'));
        $this->assertSame('0123456789', $this->body($part));

        $this->get($url, ['Range' => 'bytes=5000-6000'])->assertStatus(416);

        // Published: a plain /storage address again.
        app(VideoService::class)->publish($video);
        $this->assertSame(Disks::PUBLIC, $file->fresh()->disk);
        $this->assertStringContainsString('/storage/'.$file->id.'/', $file->fresh()->getUrl());
        Storage::disk(Disks::PUBLIC)->assertExists($file->id.'/'.$file->file_name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function traversals(): array
    {
        return [
            'parent directory' => ['../{other}/{name}'],
            'parent inside conversions' => ['conversions/../../{other}/{name}'],
            'encoded parent' => ['%2e%2e/{other}/{name}'],
            'absolute' => ['/etc/passwd'],
            'backslash' => ['..\\{other}\\{name}'],
            'current directory' => ['./{name}'],
            'another file name' => ['other.jpg'],
            'unknown folder' => ['secret/{name}'],
            'too deep' => ['conversions/x/{name}'],
            'empty segment' => ['conversions//{name}'],
            'null byte' => ["{own}\0.php"],
            'scheme' => ['file:/etc/passwd'],
        ];
    }

    #[Test]
    #[DataProvider('traversals')]
    public function a_signed_address_for_a_path_outside_the_items_own_files_is_refused(string $pattern): void
    {
        $photo = $this->photo(Album::factory()->draft()->create());
        $other = $this->photo(Album::factory()->draft()->create());
        $path = strtr($pattern, ['{other}' => (string) $other->id, '{name}' => $other->file_name, '{own}' => $photo->file_name]);

        $this->assertNull(app(MediaService::class)->resolveFile($photo, $path));

        $url = URL::temporarySignedRoute(WithheldMedia::ROUTE, now()->addMinutes(5), ['media' => $photo->id, 'path' => $path], absolute: false);
        $this->assertContains($this->get($url)->status(), [403, 404], 'Refused, never served');
    }

    #[Test]
    public function only_files_on_the_withheld_disk_are_served_even_with_a_valid_signature(): void
    {
        $published = $this->photo(Album::factory()->published()->create());
        $this->get($this->signed($published->id, $published->file_name))->assertNotFound();

        Storage::fake(Disks::PRIVATE);
        $publication = Publication::factory()->published()->create();
        $document = app(PublicationService::class)->attachFile($publication, UploadedFile::fake()->create('paper.pdf', 10, 'application/pdf'));
        $this->assertSame(Disks::PRIVATE, $document->disk);
        $this->get($this->signed($document->id, $document->file_name))->assertNotFound();

        $this->get($this->signed(999999, 'x.jpg'))->assertNotFound();
    }

    #[Test]
    public function a_queued_conversion_writes_to_the_disk_the_file_is_on_when_it_runs(): void
    {
        Queue::fake();
        $album = Album::factory()->draft()->create();
        $photo = $this->photo($album);
        $this->assertSame(Disks::WITHHELD, $photo->disk);
        $this->assertFalse($photo->hasGeneratedConversion(MediaConversions::SMALL), 'Queued, not made yet');

        // Published before the queue worker got to it: the original moves, the job reads the row afresh.
        app(AlbumService::class)->publish($album);
        $jobs = Queue::pushed(PerformConversionsJob::class);
        $this->assertNotEmpty($jobs);

        foreach ($jobs as $job) {
            app()->call([unserialize(serialize($job)), 'handle']);
        }

        $photo = $photo->fresh();
        $conversion = $photo->id.'/conversions/'.pathinfo($photo->file_name, PATHINFO_FILENAME).'-w480.webp';
        $this->assertTrue($photo->hasGeneratedConversion(MediaConversions::SMALL));
        Storage::disk(Disks::PUBLIC)->assertExists($conversion);
        Storage::disk(Disks::WITHHELD)->assertMissing($conversion);
    }

    #[Test]
    public function a_signed_address_stays_the_same_within_a_step_and_changes_with_the_file(): void
    {
        $photo = $this->photo(Album::factory()->draft()->create());

        $this->assertSame($photo->getUrl(), $photo->fresh()->getUrl());

        $replaced = $photo->fresh();
        $replaced->updated_at = now()->addMinute();
        $this->assertNotSame($photo->getUrl(), $replaced->getUrl(), 'A replaced file gets a new address');
    }

    private function photo(Album $album): Media
    {
        /** @var Media */
        return app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427), [
            MediaProperties::ALT_TEXT => 'A photo',
            MediaProperties::CAPTION => 'A caption',
        ])->fresh();
    }

    private function signed(int $media, string $path): string
    {
        return URL::temporarySignedRoute(WithheldMedia::ROUTE, now()->addMinutes(5), ['media' => $media, 'path' => $path], absolute: false);
    }

    /**
     * The first image address on the page for a media item (decoded from the HTML).
     */
    private function firstSource(string $html, Media $photo): string
    {
        preg_match('#src="('.preg_quote(WithheldMedia::PATH, '#').'/'.$photo->id.'/[^"]+)"#', $html, $match);
        $this->assertNotEmpty($match, 'Photo '.$photo->id.' is on the page through its signed address');

        return html_entity_decode($match[1]);
    }

    private function body(TestResponse $response): string
    {
        $base = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base);

        ob_start();
        $base->sendContent();

        return (string) ob_get_clean();
    }
}
