<?php

namespace Tests\Feature\Admin;

use App\Constants\AdminNavigation;
use App\Constants\ContentTypes;
use App\Constants\LaunchChecklist;
use App\Constants\Pages;
use App\Constants\SettingKeys;
use App\Livewire\Admin\Settings\SiteSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use Database\Seeders\PageContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two screens edited things the site no longer shows: Home quotes (each
 * chapter's quote is edited in Pages › Home) and the site-wide contact
 * details (the About page's contact block is edited with the About page;
 * they are no longer settings at all). They are gone from the dashboard and
 * Site settings; the old Home quotes address is simply not found (nothing
 * links there); stored values are kept.
 */
class RetiredScreensTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function home_quotes_are_no_longer_a_screen_and_the_home_chapters_are_edited_in_pages(): void
    {
        $this->seed(PageContentSeeder::class);
        $editor = User::factory()->editor()->create();

        $this->assertArrayNotHasKey('home-quotes', AdminNavigation::items());
        $this->assertArrayNotHasKey(ContentTypes::HOME_QUOTE, ContentTypes::all());
        $this->assertNotContains(ContentTypes::HOME_QUOTE, LaunchChecklist::placeholderTypes());
        $this->assertFalse(class_exists('App\\Livewire\\Admin\\HomeQuotes\\Form'));
        $this->assertFalse(class_exists('App\\Livewire\\Admin\\HomeQuotes\\Index'));
        $this->assertFalse(class_exists('App\\Policies\\HomeQuotePolicy'));
        $this->assertFalse(class_exists('App\\Http\\Requests\\Admin\\HomeQuoteRequest'));

        $this->actingAs($editor)->get(route('admin.dashboard'))->assertOk()->assertDontSee('Home quotes');
        $this->actingAs($editor)->get('/admin/content/home-quotes')->assertNotFound();
        $this->actingAs($editor)->get('/admin/content/home-quotes/7/edit')->assertNotFound();
        $this->actingAs($editor)->get('/admin/content/pages/'.Pages::HOME.'/edit')->assertOk();
    }

    #[Test]
    public function site_settings_no_longer_mention_the_contact_details_and_a_save_keeps_the_old_stored_rows(): void
    {
        $admin = User::factory()->admin()->create();
        // A value stored before the About page took over the contact details.
        Setting::query()->create(['key' => SettingKeys::CONTACT_EMAIL, 'value' => 'office@example.com']);
        app(SettingService::class)->flushCache();

        Livewire::actingAs($admin)->test(SiteSettings::class)
            ->assertDontSee('data-contact-moved', false)
            ->assertDontSee('Public contact details')
            ->assertDontSee('Edit them in Pages › About › Contact')
            ->assertDontSee('name="form.'.SettingKeys::CONTACT_EMAIL.'"', false)
            ->assertSee('Where staff notifications go')
            ->assertNotSet('form.'.SettingKeys::CONTACT_EMAIL, 'office@example.com')
            ->set('form.'.SettingKeys::NOTIFICATION_EMAIL, 'notices@example.com')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('notices@example.com', app(SettingService::class)->get(SettingKeys::NOTIFICATION_EMAIL));
        $this->assertDatabaseHas('settings', ['key' => SettingKeys::CONTACT_EMAIL, 'value' => 'office@example.com']);
    }
}
