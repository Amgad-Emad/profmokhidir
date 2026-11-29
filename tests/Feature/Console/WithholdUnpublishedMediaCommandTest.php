<?php

namespace Tests\Feature\Console;

use App\Constants\ContentStatus;
use App\Constants\Disks;
use App\Models\Album;
use App\Models\Media;
use App\Models\Video;
use App\Services\AlbumService;
use App\Services\VideoService;
use App\Support\PlaceholderImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * media:withhold-unpublished puts the files stored before withholding existed on the disk their
 * record's status calls for; a dry run changes nothing, and a second run finds nothing to do.
 */
class WithholdUnpublishedMediaCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
    }

    #[Test]
    public function it_withholds_drafts_and_trashed_records_files_publishes_the_rest_and_is_idempotent(): void
    {
        // As before this change: every file on the public disk, whatever the status.
        $draft = $this->albumWithPhoto(ContentStatus::Draft);
        $trashed = $this->albumWithPhoto(ContentStatus::Published);
        $published = $this->albumWithPhoto(ContentStatus::Published);
        Album::query()->whereKey($trashed['album']->id)->update(['deleted_at' => now()]);

        // A published record whose file was left withheld goes back.
        $video = Video::factory()->published()->create();
        $poster = app(VideoService::class)->setThumbnail($video, PlaceholderImage::grey(64, 64));
        app(\App\Services\MediaService::class)->relocate($poster, Disks::WITHHELD);

        $this->artisan('media:withhold-unpublished', ['--dry-run' => true])
            ->expectsOutputToContain('Would move 2 file(s) to the withheld disk')
            ->expectsOutputToContain('Would move 1 file(s) back to the public disk')
            ->assertSuccessful();

        $this->assertSame(Disks::PUBLIC, $draft['photo']->fresh()->disk, 'A dry run changes nothing');
        Storage::disk(Disks::PUBLIC)->assertExists($draft['photo']->id.'/'.$draft['photo']->file_name);
        $this->assertSame(Disks::WITHHELD, $poster->fresh()->disk);

        $this->artisan('media:withhold-unpublished')
            ->expectsOutputToContain('Moved 2 file(s) to the withheld disk')
            ->expectsOutputToContain('Moved 1 file(s) back to the public disk')
            ->assertSuccessful();

        foreach ([$draft['photo'], $trashed['photo']] as $photo) {
            $fresh = Media::query()->findOrFail($photo->id);
            $this->assertSame(Disks::WITHHELD, $fresh->disk);
            Storage::disk(Disks::PUBLIC)->assertMissing($photo->id.'/'.$photo->file_name);
            Storage::disk(Disks::WITHHELD)->assertExists($photo->id.'/'.$photo->file_name);
        }

        $this->assertSame(Disks::PUBLIC, $published['photo']->fresh()->disk);
        $this->assertSame(Disks::PUBLIC, $poster->fresh()->disk);
        Storage::disk(Disks::PUBLIC)->assertExists($poster->id.'/'.$poster->file_name);

        $this->artisan('media:withhold-unpublished')
            ->expectsOutputToContain('Moved 0 file(s) to the withheld disk')
            ->expectsOutputToContain('Moved 0 file(s) back to the public disk')
            ->doesntExpectOutputToContain('left behind')
            ->assertSuccessful();
    }

    #[Test]
    public function it_deletes_a_public_copy_an_interrupted_move_left_behind(): void
    {
        $draft = Album::factory()->draft()->create();
        $photo = app(AlbumService::class)->addPhoto($draft, PlaceholderImage::grey(64, 64));
        $this->assertSame(Disks::WITHHELD, $photo->disk);
        Storage::disk(Disks::PUBLIC)->put($photo->id.'/'.$photo->file_name, 'stale copy');

        $this->artisan('media:withhold-unpublished', ['--dry-run' => true])
            ->expectsOutputToContain('Would delete 1 copy(ies) an earlier move left behind')
            ->assertSuccessful();
        Storage::disk(Disks::PUBLIC)->assertExists($photo->id.'/'.$photo->file_name);

        $this->artisan('media:withhold-unpublished')
            ->expectsOutputToContain('Deleted 1 copy(ies) an earlier move left behind')
            ->assertSuccessful();
        Storage::disk(Disks::PUBLIC)->assertMissing($photo->id.'/'.$photo->file_name);
        Storage::disk(Disks::WITHHELD)->assertExists($photo->id.'/'.$photo->file_name);
    }

    #[Test]
    public function it_remakes_a_thumbnail_a_late_conversion_lost_during_a_move(): void
    {
        $draft = Album::factory()->draft()->create();
        $photo = app(AlbumService::class)->addPhoto($draft, PlaceholderImage::grey(640, 427));
        $path = $photo->getPathRelativeToRoot(\App\Constants\MediaConversions::SMALL);
        Storage::disk(Disks::WITHHELD)->delete($path);

        $this->artisan('media:withhold-unpublished', ['--dry-run' => true])
            ->expectsOutputToContain('Would remake the missing thumbnails of 1 file(s)')
            ->assertSuccessful();
        Storage::disk(Disks::WITHHELD)->assertMissing($path);

        $this->artisan('media:withhold-unpublished')
            ->expectsOutputToContain('Remade the missing thumbnails of 1 file(s)')
            ->assertSuccessful();
        Storage::disk(Disks::WITHHELD)->assertExists($path);

        $this->artisan('media:withhold-unpublished')
            ->doesntExpectOutputToContain('missing thumbnails')
            ->assertSuccessful();
    }

    /**
     * An album and its photo stored on the public disk, as every file was before withholding.
     *
     * @return array{album: Album, photo: Media}
     */
    #[Test]
    public function a_file_that_cannot_be_moved_is_reported_and_the_others_are_still_withheld(): void
    {
        $broken = $this->albumWithPhoto(ContentStatus::Draft);
        $fine = $this->albumWithPhoto(ContentStatus::Draft);
        \Illuminate\Support\Facades\Exceptions::fake();
        // The withheld disk refuses the broken photo's files (a locked or unwritable file).
        $fake = Storage::disk(Disks::WITHHELD);
        $failing = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends \Illuminate\Filesystem\LocalFilesystemAdapter
        {
            public string $refuse = '';

            public function writeStream($path, $resource, array $options = [])
            {
                if (str_starts_with((string) $path, $this->refuse)) {
                    throw new \RuntimeException('Cannot write '.$path);
                }

                return parent::writeStream($path, $resource, $options);
            }
        };
        $failing->refuse = $broken['photo']->id.'/';
        Storage::set(Disks::WITHHELD, $failing);

        $this->artisan('media:withhold-unpublished')
            ->expectsOutputToContain('Could not move 1 file(s)')
            ->assertFailed();

        $this->assertSame(Disks::WITHHELD, $fine['photo']->fresh()->disk, 'One bad file never stops the others');
        Storage::disk(Disks::PUBLIC)->assertMissing($fine['photo']->id.'/'.$fine['photo']->file_name);
        $this->assertSame(Disks::PUBLIC, $broken['photo']->fresh()->disk, 'Left where it was, for the next run');
        \Illuminate\Support\Facades\Exceptions::assertReported(\RuntimeException::class);
    }

    #[Test]
    public function it_runs_every_hour_so_a_failed_move_is_tried_again(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'media:withhold-unpublished'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function albumWithPhoto(ContentStatus $status): array
    {
        $album = Album::factory()->published()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(64, 64))->fresh();
        Album::query()->whereKey($album->id)->update(['status' => $status->value]);
        $this->assertSame(Disks::PUBLIC, $photo->disk);

        return ['album' => $album->fresh(), 'photo' => $photo];
    }
}
