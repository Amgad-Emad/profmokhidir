<?php

namespace Tests\Feature\Pages;

use App\Constants\PageDefinitions\HomeBlocks;
use App\Constants\Pages;
use App\Constants\Sections;
use App\Livewire\Admin\Pages\Edit;
use App\Livewire\Admin\Settings\SiteSettings;
use App\Models\User;
use App\Services\SectionVisibilityService;
use Database\Seeders\PageContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HiddenSectionsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_hidden_section_answers_404_to_visitors_in_every_language(): void
    {
        app(SectionVisibilityService::class)->hide([Sections::AWARDS, Sections::VIDEOS]);

        $this->get('/awards')->assertNotFound();
        $this->get('/ar/awards')->assertNotFound();
        $this->get('/videos/anything')->assertNotFound();
        $this->get('/cv')->assertOk();
    }

    #[Test]
    public function staff_still_open_it_and_are_told_it_is_hidden(): void
    {
        app(SectionVisibilityService::class)->hide([Sections::AWARDS]);

        $this->actingAs(User::factory()->editor()->create())->get('/awards')->assertOk()
            ->assertSee('data-hidden-section-banner', false);
        $this->actingAs(User::factory()->member()->create())->get('/awards')->assertNotFound();
    }

    #[Test]
    public function a_hidden_section_leaves_the_navigation_and_the_sitemap(): void
    {
        $this->get('/cv')->assertOk()->assertSee(url('/awards'), false);

        app(SectionVisibilityService::class)->hide([Sections::AWARDS]);

        $this->get('/cv')->assertOk()->assertDontSee('href="'.url('/awards').'"', false);
        $this->get(route(\App\Constants\Seo::SITEMAP_LOCALE_ROUTE, ['locale' => 'en']))->assertOk()->assertDontSee(url('/awards'));
    }

    #[Test]
    public function hidden_tributes_also_hide_the_header_tribute_button(): void
    {
        $this->get('/cv')->assertSee(url('/tributes/new'), false);

        app(SectionVisibilityService::class)->hide([Sections::TRIBUTES]);

        $this->get('/cv')->assertDontSee(url('/tributes/new'), false);
    }

    #[Test]
    public function an_admin_switches_sections_off_and_on_in_site_settings(): void
    {
        $component = Livewire::actingAs(User::factory()->admin()->create())->test(SiteSettings::class)
            ->assertSet('shown.'.Sections::AWARDS, true)
            ->set('shown.'.Sections::AWARDS, false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([Sections::AWARDS], app(SectionVisibilityService::class)->hidden());

        $component->set('shown.'.Sections::AWARDS, true)->call('save');
        $this->assertSame([], app(SectionVisibilityService::class)->hidden());
    }

    #[Test]
    public function the_home_page_drops_cards_and_buttons_that_lead_to_a_hidden_section(): void
    {
        $this->seed(PageContentSeeder::class);
        $editor = User::factory()->editor()->create();

        Livewire::actingAs($editor)->test(Edit::class, ['page' => Pages::HOME])
            ->set('form.button_story.label', 'Read the whole story')
            ->set('form.button_tribute.label', 'Sign the book of tributes')
            ->set('form.'.HomeBlocks::STORY_CARDS, [
                ['title' => 'The honours card', 'route' => 'awards'],
                ['title' => 'The tributes card', 'route' => 'tributes.create'],
            ])
            // The cards have no Arabic (the Arabic page shows the same words); the buttons do.
            ->set('arabic.'.HomeBlocks::STORY_CARDS, [])
            ->set('arabic.button_story.label', 'اقرأ القصة كاملة')
            ->set('arabic.button_tribute.label', 'وقّع سجل الوفاء')
            ->call('publish')
            ->assertHasNoErrors();
        auth()->logout();

        $buttons = ['/' => ['Read the whole story', 'Sign the book of tributes'], '/ar' => ['اقرأ القصة كاملة', 'وقّع سجل الوفاء']];

        foreach ($buttons as $home => [$story, $tribute]) {
            $this->get($home)->assertSee('The honours card')->assertSee('The tributes card')->assertSee($story)->assertSee($tribute);
        }

        app(SectionVisibilityService::class)->hide([Sections::TRIBUTES]);

        foreach ($buttons as $home => [$story, $tribute]) {
            $this->get($home)
                ->assertSee('The honours card')
                ->assertSee($story)
                ->assertDontSee('The tributes card')
                ->assertDontSee($tribute)
                ->assertDontSee('/tributes/new', false);
        }
    }
}
