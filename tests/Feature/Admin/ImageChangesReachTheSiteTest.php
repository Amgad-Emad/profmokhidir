<?php

namespace Tests\Feature\Admin;

use App\Constants\Disks;
use App\Constants\Locales;
use App\Constants\MediaProperties;
use App\Constants\PageDefinitions\HomeBlocks;
use App\Constants\Pages;
use App\Livewire\Admin\Albums\Index as AlbumIndex;
use App\Livewire\Admin\Media\Library;
use App\Livewire\Admin\Pages\Edit;
use App\Models\Album;
use App\Models\Profile;
use App\Models\User;
use App\Services\AlbumService;
use App\Services\MediaService;
use App\Services\PageService;
use Database\Seeders\PageContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What editors change about an image shows on the public site at once, in both
 * languages; an image uploaded in Admin › Pages can be managed from the media
 * library; and deleting a photo says which pages it leaves.
 */
class ImageChangesReachTheSiteTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Disks::PUBLIC);
        $this->seed(PageContentSeeder::class);
        $this->editor = User::factory()->editor()->create();
    }

    #[Test]
    public function image_details_saved_on_their_own_show_on_the_cached_public_page_in_both_languages(): void
    {
        $profile = Profile::factory()->published()->withPortrait()->create(['name' => ['en' => 'Mohamed Osman Khidir', 'ar' => 'محمد عثمان خضر']]);
        $portrait = $profile->refresh()->portrait();

        // The public page is cached with the portrait's details as they are.
        $this->get('/about')->assertSee('Placeholder portrait of Professor Mohamed Osman Khidir');

        Livewire::actingAs($this->editor)->test(Library::class)
            ->call('edit', $portrait->getKey())
            ->set('details.alt_text', 'The professor at his desk')
            ->call('saveDetails')
            ->assertHasNoErrors();

        $this->get('/about')->assertSee('The professor at his desk')->assertDontSee('Placeholder portrait of Professor Mohamed Osman Khidir');

        app(MediaService::class)->updateProperties($portrait->fresh(), [MediaProperties::translationPath(Locales::AR, MediaProperties::ALT_TEXT) => 'الأستاذ في مكتبه']);

        $this->get('/ar/about')->assertSee('الأستاذ في مكتبه');
    }

    #[Test]
    public function a_removed_image_leaves_the_cached_public_page_at_once(): void
    {
        $profile = Profile::factory()->published()->withPortrait()->create();
        $portrait = $profile->refresh()->portrait();

        $this->get('/about')->assertSee('Placeholder portrait of Professor Mohamed Osman Khidir');

        app(MediaService::class)->remove($portrait, $this->editor);

        $this->get('/about')->assertDontSee('Placeholder portrait of Professor Mohamed Osman Khidir');
    }

    #[Test]
    public function an_image_uploaded_in_a_page_editor_can_be_managed_from_the_media_library(): void
    {
        $pages = app(PageService::class);
        $home = $pages->findByKey(Pages::HOME);
        $image = $pages->uploadImage($home, 'hero_image', UploadedFile::fake()->image('hero.jpg', 40, 30), [], $this->editor);

        $usage = app(MediaService::class)->usage($image->fresh());
        $this->assertSame(__(Pages::get(Pages::HOME)['title']), $usage['label']);
        $this->assertSame(route(Pages::EDIT_ROUTE, [Pages::ROUTE_PARAMETER => Pages::HOME]), $usage['url']);

        Livewire::actingAs($this->editor)->test(Library::class)
            ->call('edit', $image->getKey())
            ->assertOk()
            ->assertSee('data-details-dialog', false)
            ->set('details.alt_text', 'The hero image')
            ->call('saveDetails')
            ->assertHasNoErrors()
            ->call('confirm', Library::ACTION_DELETE, $image->getKey())
            ->call('delete')
            ->assertOk();

        $this->assertNull(app(MediaService::class)->find((int) $image->getKey()));

        // Someone who may not edit pages still may not.
        $member = User::factory()->member()->create();
        $other = $pages->uploadImage($home, 'hero_image', UploadedFile::fake()->image('hero-2.jpg', 40, 30), [], $this->editor);
        Livewire::actingAs($member)->test(Library::class)->assertForbidden();
        $this->assertNotNull(app(MediaService::class)->find((int) $other->getKey()));
    }

    #[Test]
    public function deleting_an_album_photo_says_which_pages_show_it_too(): void
    {
        $album = Album::factory()->published()->withPhotos(2)->create(['title' => 'Field days']);
        [$used, $unused] = app(MediaService::class)->inCollection($album, 'photos')->values()->all();

        app()->setLocale(Locales::EN);
        Livewire::actingAs($this->editor)->test(Edit::class, ['page' => Pages::HOME])
            ->set('form.'.HomeBlocks::CHAPTER_ITEMS, [['years' => '1960–1969', 'm1_title' => 'First', 'media_id' => $used->getKey()]])
            ->call('publish')
            ->assertHasNoErrors();

        $media = app(MediaService::class);
        $this->assertSame([__(Pages::get(Pages::HOME)['title'])], $media->shownOnPages($used->fresh()));
        $this->assertSame([], $media->shownOnPages($unused->fresh()));

        Livewire::actingAs($this->editor)->test(Library::class)
            ->call('confirm', Library::ACTION_DELETE, $used->getKey())
            ->assertSee('data-usage-pages', false)
            ->assertSee('It is also shown on')
            ->call('cancelConfirmation')
            ->call('confirm', Library::ACTION_DELETE, $unused->getKey())
            ->assertDontSee('data-usage-pages', false);
    }

    #[Test]
    public function the_albums_list_shows_the_chosen_cover_and_the_library_finds_arabic_words(): void
    {
        $album = Album::factory()->published()->withPhotos(2)->create(['title' => 'Field days']);
        [$first, $second] = app(MediaService::class)->inCollection($album, 'photos')->values()->all();
        app(AlbumService::class)->setCover($album, $second);

        Livewire::actingAs($this->editor)->test(AlbumIndex::class)
            ->assertSee('/storage/'.$second->getKey().'/', false)
            ->assertDontSee('/storage/'.$first->getKey().'/', false);

        app(MediaService::class)->updateProperties($second->fresh(), [MediaProperties::translationPath(Locales::AR, MediaProperties::PLACE) => 'الجزيرة']);

        Livewire::actingAs($this->editor)->test(Library::class)
            ->set('search', 'الجزيرة')
            ->assertSee($second->file_name)
            ->assertDontSee($first->file_name);
    }
}
