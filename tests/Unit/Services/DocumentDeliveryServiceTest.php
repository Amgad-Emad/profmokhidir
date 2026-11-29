<?php

namespace Tests\Unit\Services;

use App\Constants\Disks;
use App\Constants\DocumentDelivery;
use App\Constants\MediaCollections;
use App\Models\Publication;
use App\Models\TeachingMaterial;
use App\Services\DocumentDeliveryService;
use App\Services\MediaService;
use App\Support\PlaceholderDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * documents:reconcile-disks: files left on the public disk (from before the
 * reader) move to the private disk, PDFs switch to "read on this site" when
 * asked, other files stay downloadable, and a second run changes nothing.
 */
class DocumentDeliveryServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        Storage::fake(Disks::PRIVATE);
    }

    #[Test]
    public function stored_files_move_to_the_private_disk_and_pdfs_switch_to_reading_on_the_site(): void
    {
        $media = app(MediaService::class);
        $paper = Publication::factory()->published()->downloadable()->create();
        $slides = TeachingMaterial::factory()->published()->downloadable()->create();
        // As before the reader: both on the public disk, one a PDF, one a PowerPoint.
        $media->attach($paper, PlaceholderDocument::pdf('Paper'), MediaCollections::FILE, [], Disks::PUBLIC);
        $media->attach($slides, UploadedFile::fake()->create('slides.pptx', 20), MediaCollections::FILE, [], Disks::PUBLIC);

        $service = app(DocumentDeliveryService::class);
        $this->assertSame(['moved' => 2, 'switched' => 1, 'kept' => 1, 'orphans' => 0], $service->reconcile(makePdfsViewOnly: true, dryRun: true));
        $this->assertSame(Disks::PUBLIC, $paper->refresh()->file()->disk, 'A dry run changes nothing');

        $this->assertSame(['moved' => 2, 'switched' => 1, 'kept' => 1, 'orphans' => 0], $service->reconcile(makePdfsViewOnly: true));

        $this->assertSame(Disks::PRIVATE, $paper->refresh()->file()->disk);
        $this->assertSame(Disks::PRIVATE, $slides->refresh()->file()->disk);
        $this->assertSame(DocumentDelivery::ViewOnly, $paper->delivery);
        $this->assertSame(DocumentDelivery::Download, $slides->delivery, 'A PowerPoint cannot be read on the site');

        $this->assertSame(['moved' => 0, 'switched' => 0, 'kept' => 1, 'orphans' => 0], $service->reconcile(makePdfsViewOnly: true));
    }

    #[Test]
    public function the_command_reports_what_it_did(): void
    {
        $paper = Publication::factory()->published()->downloadable()->create();
        app(MediaService::class)->attach($paper, PlaceholderDocument::pdf('Paper'), MediaCollections::FILE, [], Disks::PUBLIC);

        $this->artisan('documents:reconcile-disks', ['--make-pdfs-view-only' => true])
            ->expectsOutputToContain('Moved 1 file(s) to the private disk.')
            ->expectsOutputToContain('Switched 1 PDF(s) to read on this site')
            ->assertSuccessful();

        $this->assertTrue($paper->refresh()->isViewOnly());
    }
}
