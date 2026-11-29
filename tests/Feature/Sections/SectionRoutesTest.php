<?php

namespace Tests\Feature\Sections;

use App\Constants\Sections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every public section has its own route, written out in routes/web.php (there
 * is no placeholder page any more), and the navigation marks the current one.
 * Each section's page is covered by its own feature tests in tests/Feature/Pages.
 */
class SectionRoutesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{string}>
     */
    public static function sections(): iterable
    {
        foreach (Sections::all() as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('sections')]
    public function each_section_has_its_own_named_route_at_its_path(string $key): void
    {
        $section = Sections::definitions()[$key];
        $route = app('router')->getRoutes()->getByName($section['route']);

        $this->assertNotNull($route, "{$key} has a named route");
        $this->assertSame(url($section['path']), route($section['route']));
        $this->assertStringNotContainsString('Placeholder', (string) $route->getActionName());
    }

    #[Test]
    public function the_placeholder_page_for_unbuilt_sections_is_gone(): void
    {
        $this->assertFalse(class_exists('App\\Http\\Controllers\\SectionPlaceholderController'));
        $this->assertFalse(view()->exists('sections.placeholder'));
    }

    #[Test]
    #[DataProvider('sections')]
    public function the_current_section_is_marked_in_the_navigation(string $key): void
    {
        $section = Sections::definitions()[$key];
        $html = $this->get($section['path'])->assertOk()->getContent();

        preg_match_all('/<a href="([^"]+)"[^>]*aria-current="page"[^>]*>/', $html, $matches);

        $this->assertNotEmpty($matches[1], 'The current section carries aria-current="page"');
        $this->assertSame([route($section['route'])], array_values(array_unique($matches[1])), 'Only the current section is marked');
    }

    #[Test]
    public function the_home_page_links_to_the_about_section_and_marks_nothing_current(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('href="'.route('about').'"', false)
            ->assertDontSee('aria-current="page"', false);
    }
}
