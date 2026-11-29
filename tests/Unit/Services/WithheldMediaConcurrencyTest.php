<?php

namespace Tests\Unit\Services;

use App\Constants\AuditAction;
use App\Constants\CacheKeys;
use App\Constants\ContentStatus;
use App\Constants\Disks;
use App\Constants\MediaCollections;
use App\Constants\MediaConversions;
use App\Constants\WithheldMedia;
use App\Models\Album;
use App\Models\AuditLog;
use App\Models\Award;
use App\Models\Media;
use App\Models\User;
use App\Services\AlbumService;
use App\Services\AwardService;
use App\Services\MediaService;
use App\Services\MediaVisibilityService;
use App\Support\PlaceholderImage;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\ResponsiveImages\Events\ResponsiveImagesGeneratedEvent;
use Tests\TestCase;

/**
 * The withheld-media moves (MediaVisibilityService, SpatieMediaRepository::relocate()) hold up
 * when two moves meet, when a queued conversion finishes after a move, when a duplicate is made,
 * when a disk fails, and when the conversions sit on another disk than the original.
 */
class WithheldMediaConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
    }

    #[Test]
    public function cleaning_up_another_disk_never_deletes_the_only_copy_of_the_original(): void
    {
        $album = Album::factory()->published()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(64, 64))->fresh();
        $original = $photo->id.'/'.$photo->file_name;
        // As after a replacement written during a move: the original sits only on the other disk.
        Storage::disk(Disks::WITHHELD)->put($original, Storage::disk(Disks::PUBLIC)->get($original));
        Storage::disk(Disks::PUBLIC)->delete($original);

        $this->assertTrue(app(\App\Repositories\Contracts\MediaRepositoryInterface::class)->removeLeftovers($photo, Disks::WITHHELD));

        Storage::disk(Disks::PUBLIC)->assertExists($original);
        Storage::disk(Disks::WITHHELD)->assertMissing($original);
    }

    #[Test]
    public function a_replacement_goes_to_the_disk_the_row_names_even_from_a_stale_copy(): void
    {
        $album = Album::factory()->draft()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(64, 64))->fresh();
        $stale = $photo->fresh();
        $this->assertSame(Disks::WITHHELD, $stale->disk);

        // Another request publishes the album: the row now names the public disk.
        app(AlbumService::class)->publish($album);
        $this->assertSame(Disks::PUBLIC, $photo->fresh()->disk);

        $replaced = app(MediaService::class)->replace($stale, PlaceholderImage::grey(80, 60));

        $this->assertSame(Disks::PUBLIC, $replaced->disk);
        Storage::disk(Disks::PUBLIC)->assertExists($replaced->id.'/'.$replaced->file_name);
        Storage::disk(Disks::WITHHELD)->assertMissing($replaced->id.'/'.$replaced->file_name);
    }

    #[Test]
    public function an_opposite_move_while_another_holds_the_lock_does_nothing_and_no_file_is_lost(): void
    {
        $album = Album::factory()->draft()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        $files = Storage::disk(Disks::WITHHELD)->allFiles((string) $photo->id);
        $this->assertGreaterThan(1, count($files), 'The original and its conversions');

        // Request A publishes: the row already points at public when the withheld copy is deleted.
        // Request B unpublishes at that very moment, from the row as it then reads.
        Sleep::fake(syncWithCarbon: true);
        $blocked = false;
        $b = null;
        $this->spyOn(Disks::WITHHELD, onDeleteDirectory: function () use ($photo, $files, &$blocked, &$b): void {
            if ($b !== null) {
                return;
            }

            $b = Media::query()->findOrFail($photo->id);
            $this->assertSame(Disks::PUBLIC, $b->disk);

            try {
                app(MediaService::class)->relocate($b, Disks::WITHHELD);
            } catch (LockTimeoutException) {
                $blocked = true;
            }

            $this->assertEqualsCanonicalizing($files, Storage::disk(Disks::PUBLIC)->allFiles((string) $photo->id), 'B touched nothing');
        });

        app(MediaService::class)->relocate($photo, Disks::PUBLIC);

        $this->assertTrue($blocked, 'B waited for A and gave up: it moved nothing');
        $this->assertEqualsCanonicalizing($files, Storage::disk(Disks::PUBLIC)->allFiles((string) $photo->id));
        $this->assertSame([], Storage::disk(Disks::WITHHELD)->allFiles((string) $photo->id));

        $this->assertTrue(Cache::lock(WithheldMedia::LOCK_PREFIX.$photo->id, 1)->get(), 'A released the lock');
        Cache::lock(WithheldMedia::LOCK_PREFIX.$photo->id)->forceRelease();

        // B tries again with a copy of the row read before A started (it still says withheld):
        // once it holds the lock it starts from where the files really are.
        $b->forceFill(['disk' => Disks::WITHHELD, 'conversions_disk' => Disks::WITHHELD])->syncOriginal();
        app(MediaService::class)->relocate($b, Disks::WITHHELD);

        $this->assertSame(Disks::WITHHELD, $photo->fresh()->disk);
        $this->assertEqualsCanonicalizing($files, Storage::disk(Disks::WITHHELD)->allFiles((string) $photo->id));
        $this->assertSame([], Storage::disk(Disks::PUBLIC)->allFiles((string) $photo->id));
    }

    #[Test]
    public function a_conversion_a_queued_job_writes_to_the_old_disk_after_a_move_is_moved_to_the_new_one(): void
    {
        $album = Album::factory()->published()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        // The job loaded the row while it was public.
        $job = Media::query()->findOrFail($photo->id);
        $path = $job->getPathRelativeToRoot(MediaConversions::SMALL);
        $responsive = $photo->id.'/responsive-images/late___media_library_original_320_213.webp';

        // The album is unpublished while the job runs: the row's conversions_disk changes.
        app(AlbumService::class)->unpublish($album);
        $this->assertSame(Disks::WITHHELD, $photo->fresh()->conversions_disk);

        // The job still writes to public, then announces it.
        Storage::disk(Disks::PUBLIC)->put($path, 'late conversion');
        Storage::disk(Disks::PUBLIC)->put($responsive, 'late responsive image');
        event(new ConversionHasBeenCompletedEvent($job, ConversionCollection::createForMedia($job)->getByName(MediaConversions::SMALL)));
        event(new ResponsiveImagesGeneratedEvent($job));

        Storage::disk(Disks::PUBLIC)->assertMissing($path);
        Storage::disk(Disks::PUBLIC)->assertMissing($responsive);
        $this->assertFalse(Storage::disk(Disks::PUBLIC)->directoryExists((string) $photo->id));
        $this->assertSame('late conversion', Storage::disk(Disks::WITHHELD)->get($path));
        $this->assertSame('late responsive image', Storage::disk(Disks::WITHHELD)->get($responsive));
    }

    #[Test]
    public function a_conversion_the_move_lost_on_the_way_is_made_again_on_the_new_disk(): void
    {
        $album = Album::factory()->published()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        $job = Media::query()->findOrFail($photo->id);
        $path = $job->getPathRelativeToRoot(MediaConversions::SMALL);

        // Written to public after the move listed the files, deleted with the old directory.
        app(AlbumService::class)->unpublish($album);
        Storage::disk(Disks::WITHHELD)->delete($path);
        event(new ConversionHasBeenCompletedEvent($job, ConversionCollection::createForMedia($job)->getByName(MediaConversions::SMALL)));

        Storage::disk(Disks::WITHHELD)->assertExists($path);
        Storage::disk(Disks::PUBLIC)->assertMissing($path);
        $this->assertTrue($photo->fresh()->hasGeneratedConversion(MediaConversions::SMALL));
    }

    #[Test]
    public function reconcile_keeps_a_conversion_found_only_on_the_disk_it_cleans_and_remakes_one_found_nowhere(): void
    {
        $album = Album::factory()->draft()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        $small = $photo->getPathRelativeToRoot(MediaConversions::SMALL);
        $medium = $photo->getPathRelativeToRoot(MediaConversions::MEDIUM);

        // A late job left the only copy of one conversion on public; another one is gone altogether.
        Storage::disk(Disks::PUBLIC)->put($small, Storage::disk(Disks::WITHHELD)->get($small));
        Storage::disk(Disks::WITHHELD)->delete([$small, $medium]);

        $dry = app(MediaVisibilityService::class)->reconcile(dryRun: true);
        $this->assertSame(1, $dry['leftovers']);
        Storage::disk(Disks::PUBLIC)->assertExists($small);

        $result = app(MediaVisibilityService::class)->reconcile();

        $this->assertSame(['withheld' => 0, 'published' => 0, 'leftovers' => 1, 'regenerated' => 1, 'failed' => 0], $result);
        Storage::disk(Disks::WITHHELD)->assertExists($small);
        Storage::disk(Disks::WITHHELD)->assertExists($medium);
        $this->assertFalse(Storage::disk(Disks::PUBLIC)->directoryExists((string) $photo->id));
        $this->assertSame(['withheld' => 0, 'published' => 0, 'leftovers' => 0, 'regenerated' => 0, 'failed' => 0], app(MediaVisibilityService::class)->reconcile());
    }

    #[Test]
    public function a_duplicate_of_a_published_album_never_writes_its_copies_to_the_public_disk(): void
    {
        // Even when the conversions disk is set apart (MEDIA_CONVERSIONS_DISK).
        config(['media-library.conversions_disk_name' => Disks::PUBLIC]);
        $album = Album::factory()->published()->create();
        app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(320, 213));

        $written = [];
        $record = function (Media $media, string $disk) use ($album, &$written): void {
            if ((int) $media->model_id !== $album->id) {
                $written[] = $disk;
            }
        };
        Event::listen(MediaHasBeenAddedEvent::class, fn (MediaHasBeenAddedEvent $event) => $record($event->media, (string) $event->media->disk));
        Event::listen(ConversionHasBeenCompletedEvent::class, fn (ConversionHasBeenCompletedEvent $event) => $record($event->media, (string) $event->media->conversions_disk));
        Event::listen(ResponsiveImagesGeneratedEvent::class, fn (ResponsiveImagesGeneratedEvent $event) => $record($event->media, (string) $event->media->conversions_disk));

        $copy = app(AlbumService::class)->duplicate($album);

        $copies = app(MediaService::class)->inCollection($copy->fresh(), MediaCollections::PHOTOS);
        $this->assertCount(2, $copies);
        $this->assertNotEmpty($written);
        $this->assertSame([Disks::WITHHELD], array_values(array_unique($written)), 'Every file of the copy was written to the withheld disk');

        foreach ($copies as $copied) {
            $this->assertSame(Disks::WITHHELD, $copied->disk);
            $this->assertSame(Disks::WITHHELD, $copied->conversions_disk);
            $this->assertFalse(Storage::disk(Disks::PUBLIC)->directoryExists((string) $copied->id));
            Storage::disk(Disks::WITHHELD)->assertExists($copied->getPathRelativeToRoot(MediaConversions::SMALL));
        }
    }

    #[Test]
    public function a_failed_move_is_reported_and_the_unpublish_is_still_audited_and_the_cache_flushed(): void
    {
        $actor = User::factory()->create();
        $award = Award::factory()->published()->create();
        $image = app(AwardService::class)->addImage($award, PlaceholderImage::grey(64, 64));
        Cache::put(CacheKeys::AWARDS, 'stale listing');
        Exceptions::fake();
        $healthy = Storage::disk(Disks::WITHHELD);
        $disk = $this->spyOn(Disks::WITHHELD, onWrite: fn () => throw new RuntimeException('The withheld disk is full.'));

        $unpublished = app(AwardService::class)->unpublish($award, $actor);

        $this->assertSame(ContentStatus::Draft, $unpublished->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::CONTENT_UNPUBLISHED)->where('subject_id', $award->id)->count());
        $this->assertFalse(Cache::has(CacheKeys::AWARDS));
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'The withheld disk is full.');
        $this->assertNotNull($disk->stream);
        $this->assertFalse(is_resource($disk->stream), 'The read stream was closed');

        // Left where it was, for the next sync or the command to retry.
        $this->assertSame(Disks::PUBLIC, $image->fresh()->disk);
        Storage::disk(Disks::PUBLIC)->assertExists($image->id.'/'.$image->file_name);
        $this->assertTrue(Cache::lock(WithheldMedia::LOCK_PREFIX.$image->id, 1)->get(), 'The lock was released');
        Cache::lock(WithheldMedia::LOCK_PREFIX.$image->id)->forceRelease();

        Storage::set(Disks::WITHHELD, $healthy);
        $this->assertSame(1, app(MediaVisibilityService::class)->reconcile()['withheld']);
        $this->assertSame(Disks::WITHHELD, $image->fresh()->disk);
        Storage::disk(Disks::WITHHELD)->assertExists($image->id.'/'.$image->file_name);
        Storage::disk(Disks::PUBLIC)->assertMissing($image->id.'/'.$image->file_name);
    }

    #[Test]
    public function reconcile_moves_conversions_left_on_the_other_disk_and_attach_keeps_a_drafts_conversions_withheld(): void
    {
        // As MediaService::attach() did before: MEDIA_CONVERSIONS_DISK overrode the withheld disk.
        config(['media-library.conversions_disk_name' => Disks::PUBLIC]);
        $album = Album::factory()->draft()->create();
        $old = $album->addMedia(PlaceholderImage::grey(640, 427))->toMediaCollection(MediaCollections::PHOTOS, Disks::WITHHELD);
        $this->assertSame(Disks::PUBLIC, $old->conversions_disk);
        Storage::disk(Disks::PUBLIC)->assertExists($old->getPathRelativeToRoot(MediaConversions::SMALL));

        // A new upload now keeps them with the original.
        $new = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        $this->assertSame(Disks::WITHHELD, $new->conversions_disk);
        $this->assertFalse(Storage::disk(Disks::PUBLIC)->directoryExists((string) $new->id));
        Storage::disk(Disks::WITHHELD)->assertExists($new->getPathRelativeToRoot(MediaConversions::SMALL));

        config(['media-library.conversions_disk_name' => null]);
        $result = app(MediaVisibilityService::class)->reconcile();

        $this->assertSame(1, $result['withheld']);
        $fresh = $old->fresh();
        $this->assertSame(Disks::WITHHELD, $fresh->disk);
        $this->assertSame(Disks::WITHHELD, $fresh->conversions_disk);
        Storage::disk(Disks::WITHHELD)->assertExists($fresh->getPathRelativeToRoot(MediaConversions::SMALL));
        $this->assertFalse(Storage::disk(Disks::PUBLIC)->directoryExists((string) $old->id));
        $this->assertSame(0, app(MediaVisibilityService::class)->reconcile()['withheld']);
    }

    /**
     * Swap a faked disk for one that runs a callback before each stream write or directory
     * delete (the last stream written is kept in ->stream).
     */
    private function spyOn(string $disk, ?Closure $onWrite = null, ?Closure $onDeleteDirectory = null): LocalFilesystemAdapter
    {
        $fake = Storage::disk($disk);

        $spy = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends LocalFilesystemAdapter
        {
            public ?Closure $onWrite = null;

            public ?Closure $onDeleteDirectory = null;

            /** @var resource|null */
            public mixed $stream = null;

            public function writeStream($path, $resource, array $options = [])
            {
                $this->stream = $resource;

                if ($this->onWrite !== null) {
                    ($this->onWrite)($path);
                }

                return parent::writeStream($path, $resource, $options);
            }

            public function deleteDirectory($directory)
            {
                if ($this->onDeleteDirectory !== null) {
                    ($this->onDeleteDirectory)($directory);
                }

                return parent::deleteDirectory($directory);
            }
        };
        $spy->onWrite = $onWrite;
        $spy->onDeleteDirectory = $onDeleteDirectory;
        Storage::set($disk, $spy);

        return $spy;
    }
}
