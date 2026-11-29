<?php

namespace Tests\Unit\Services;

use App\Constants\Disks;
use App\Constants\MediaCollections;
use App\Constants\WithheldMedia;
use App\Models\Album;
use App\Models\Award;
use App\Models\Concerns\Publishable;
use App\Models\Media;
use App\Models\OtherItem;
use App\Models\Profile;
use App\Models\Video;
use App\Services\AlbumService;
use App\Services\AwardService;
use App\Services\MediaService;
use App\Services\MediaVisibilityService;
use App\Services\OtherItemService;
use App\Services\PageService;
use App\Services\ProfileService;
use App\Services\VideoService;
use App\Support\PlaceholderImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\MediaLibrary\HasMedia;
use Tests\TestCase;

class MediaVisibilityServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        Storage::fake(Disks::PRIVATE);
    }

    #[Test]
    public function every_publishable_models_public_collection_is_withheld_while_hidden(): void
    {
        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

            if (! class_exists($class) || ! in_array(Publishable::class, class_uses_recursive($class), true) || ! is_subclass_of($class, HasMedia::class)) {
                continue;
            }

            /** @var HasMedia $model */
            $model = new $class;
            $model->registerMediaCollections();

            foreach ($model->mediaCollections as $collection) {
                if ($collection->diskName === Disks::PUBLIC) {
                    $this->assertContains($collection->name, WithheldMedia::collectionsOf($class), $class.' › '.$collection->name.' is public but not withheld while hidden');
                }
            }
        }

        $this->assertSame([], WithheldMedia::collectionsOf(\App\Models\PageBlock::class), 'Page images are left alone');
    }

    #[Test]
    public function a_new_upload_on_a_hidden_record_goes_straight_to_the_withheld_disk(): void
    {
        $draft = Award::factory()->draft()->create();
        $published = Award::factory()->published()->create();

        $hidden = app(AwardService::class)->addImage($draft, PlaceholderImage::grey(64, 64));
        $shown = app(AwardService::class)->addImage($published, PlaceholderImage::grey(64, 64));

        $this->assertSame(Disks::WITHHELD, $hidden->disk);
        $this->assertSame(Disks::PUBLIC, $shown->disk);
        Storage::disk(Disks::WITHHELD)->assertExists($hidden->id.'/'.$hidden->file_name);
        Storage::disk(Disks::PUBLIC)->assertExists($shown->id.'/'.$shown->file_name);

        // A trashed record's new file is withheld too.
        app(AwardService::class)->delete($published);
        $this->assertSame(Disks::WITHHELD, app(MediaService::class)->attach($published->fresh() ?? Award::withTrashed()->findOrFail($published->id), PlaceholderImage::grey(32, 32), MediaCollections::AWARD_IMAGES)->disk);
    }

    #[Test]
    public function awards_other_items_and_videos_follow_their_status_through_the_content_service(): void
    {
        $award = Award::factory()->draft()->create();
        $image = app(AwardService::class)->addImage($award, PlaceholderImage::grey(64, 64));

        $item = OtherItem::factory()->draft()->create();
        $other = app(OtherItemService::class)->addMedia($item, PlaceholderImage::grey(64, 64));

        $video = Video::factory()->draft()->create();
        $poster = app(VideoService::class)->setThumbnail($video, PlaceholderImage::grey(64, 64));

        foreach ([$image, $other, $poster] as $media) {
            $this->assertSame(Disks::WITHHELD, $media->fresh()->disk);
        }

        app(AwardService::class)->update($award, ['status' => 'published']);
        app(OtherItemService::class)->publish($item);
        app(VideoService::class)->publish($video);

        foreach ([$image, $other, $poster] as $media) {
            $fresh = $media->fresh();
            $this->assertSame(Disks::PUBLIC, $fresh->disk);
            Storage::disk(Disks::PUBLIC)->assertExists($fresh->id.'/'.$fresh->file_name);
            Storage::disk(Disks::WITHHELD)->assertMissing($fresh->id.'/'.$fresh->file_name);
        }

        app(AwardService::class)->update($award->fresh(), ['status' => 'draft']);
        $this->assertSame(Disks::WITHHELD, $image->fresh()->disk);
    }

    #[Test]
    public function the_portrait_of_an_unpublished_profile_is_withheld_until_it_is_published(): void
    {
        $profiles = app(ProfileService::class);
        $profile = $profiles->save(['name' => 'Prof. Mohamed Osman Khidir', 'status' => 'draft']);
        $portrait = $profiles->setPortrait($profile, PlaceholderImage::grey(64, 80));

        $this->assertSame(Disks::WITHHELD, $portrait->disk);

        $profiles->save(['name' => 'Prof. Mohamed Osman Khidir', 'status' => 'published']);

        $this->assertSame(Disks::PUBLIC, $portrait->fresh()->disk);
        $this->assertSame($portrait->id, $profiles->current()?->portrait()?->id);
    }

    #[Test]
    public function a_duplicate_of_a_published_album_is_a_draft_whose_copies_are_withheld(): void
    {
        $album = Album::factory()->published()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(64, 64));

        $copy = app(AlbumService::class)->duplicate($album);
        $copied = app(MediaService::class)->inCollection($copy->fresh(), MediaCollections::PHOTOS)->first();

        $this->assertNotNull($copied);
        $this->assertSame(Disks::WITHHELD, $copied->disk);
        Storage::disk(Disks::WITHHELD)->assertExists($copied->id.'/'.$copied->file_name);
        $this->assertSame(Disks::PUBLIC, $photo->fresh()->disk, 'The original stays public');
    }

    #[Test]
    public function relocating_keeps_the_media_row_and_moves_the_original_and_its_conversions(): void
    {
        $album = Album::factory()->published()->create();
        $photo = app(AlbumService::class)->addPhoto($album, PlaceholderImage::grey(640, 427));
        $files = Storage::disk(Disks::PUBLIC)->allFiles((string) $photo->id);
        $this->assertGreaterThan(1, count($files), 'The original and its conversions');

        app(MediaService::class)->relocate($photo, Disks::WITHHELD);

        $this->assertSame(1, Media::query()->where('model_id', $album->id)->count());
        $this->assertSame([], Storage::disk(Disks::PUBLIC)->allFiles((string) $photo->id));
        $this->assertFalse(Storage::disk(Disks::PUBLIC)->directoryExists((string) $photo->id));
        $this->assertEqualsCanonicalizing($files, Storage::disk(Disks::WITHHELD)->allFiles((string) $photo->id));
        $this->assertTrue($photo->fresh()->hasGeneratedConversion('w480'));

        // Already there: nothing to do.
        app(MediaService::class)->relocate($photo->fresh(), Disks::WITHHELD);
        $this->assertEqualsCanonicalizing($files, Storage::disk(Disks::WITHHELD)->allFiles((string) $photo->id));
    }

    #[Test]
    public function page_images_and_documents_are_never_moved(): void
    {
        $visibility = app(MediaVisibilityService::class);
        $pages = app(PageService::class);
        $pages->install();

        $block = \App\Models\PageBlock::query()->firstOrFail();
        $image = app(MediaService::class)->attach($block, PlaceholderImage::grey(64, 64), MediaCollections::PAGE_IMAGES);
        $this->assertSame(Disks::PUBLIC, $image->disk);
        $this->assertNull($visibility->targetDisk($image, $block));

        $publication = \App\Models\Publication::factory()->draft()->create();
        $document = app(\App\Services\PublicationService::class)->attachFile($publication, \Illuminate\Http\UploadedFile::fake()->create('paper.pdf', 10, 'application/pdf'));
        $this->assertSame(Disks::PRIVATE, $document->disk);
        $this->assertNull($visibility->targetDisk($document, $publication));
        $this->assertSame(0, $visibility->sync($publication));
        $this->assertSame(Disks::PRIVATE, $document->fresh()->disk);
    }
}
