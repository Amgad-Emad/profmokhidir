<?php

namespace Tests\Feature\Pages;

use App\Constants\CvSection;
use App\Models\CvEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CvPageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_renders_the_section_header_and_an_empty_state_without_published_entries(): void
    {
        CvEntry::factory()->draft()->create(['title' => 'Draft lecturer post']);

        $this->get(route('cv'))
            ->assertOk()
            ->assertSee('<title>CV and Achievements · ', false)
            ->assertSeeInOrder(['chapter-opening', '<span class="sr-only">Chapter </span>II</span>', 'CV &amp; Achievements', 'rule-brass', 'id="section-title"', '<span class="caps">CV</span> and Achievements'], false)
            ->assertSee('The curriculum vitae is being compiled and will appear here once it is published.')
            ->assertDontSee('Draft lecturer post')
            ->assertDontSee('Last updated')
            ->assertDontSee('livewire', false);
    }

    #[Test]
    public function it_sets_entries_as_a_ledger_by_section_with_a_sticky_index_and_last_updated_date(): void
    {
        CvEntry::factory()->published()->section(CvSection::Achievement)->create([
            'title' => 'Fellow of the Academy', 'organisation' => 'Sudanese Academy of Sciences', 'role_description' => null,
            'start_year' => 2005, 'end_year' => 2005, 'last_updated_at' => '2024-03-12', 'sort_order' => 1,
        ]);
        CvEntry::factory()->published()->section(CvSection::Education)->create([
            'title' => 'PhD in Agronomy', 'organisation' => 'University of Reading', 'role_description' => 'Thesis on sorghum water use.',
            'start_year' => 1969, 'end_year' => 1972, 'last_updated_at' => '2023-01-01', 'sort_order' => 1,
        ]);
        CvEntry::factory()->published()->section(CvSection::Education)->create([
            'title' => 'BSc in Agriculture', 'organisation' => '', 'role_description' => '',
            'start_year' => 1962, 'end_year' => 1966, 'last_updated_at' => null, 'sort_order' => 2,
        ]);
        CvEntry::factory()->published()->section(CvSection::Appointment)->current()->create([
            'title' => 'Professor Emeritus', 'organisation' => 'University of Khartoum', 'start_year' => 1998, 'last_updated_at' => '2022-06-30', 'sort_order' => 1,
        ]);
        CvEntry::factory()->draft()->section(CvSection::Leadership)->create(['title' => 'Draft dean post', 'last_updated_at' => '2025-01-01']);

        $response = $this->get(route('cv'))->assertOk();

        $response
            ->assertSeeInOrder(['class="cv-ledger__updated"', '<span class="smallcaps">Last updated</span>', '<time datetime="2024-03-12">12 March 2024</time>'], false)
            ->assertSeeInOrder(['<nav class="cv-ledger__index" aria-labelledby="cv-index-title">', 'Sections',
                'href="#cv-education"', 'Education', '>2<', 'href="#cv-appointment"', 'Appointments', '>1<', 'href="#cv-achievement"', 'Achievements', '>1<'], false)
            ->assertSeeInOrder([
                'id="cv-education"', 'chapter-opening', 'id="cv-education-title"', 'Education',
                'class="ledger"', 'class="ledger__years">1969–1972', 'PhD in Agronomy', 'University of Reading', 'Thesis on sorghum water use.',
                'class="ledger__years">1962–1966', 'BSc in Agriculture',
                'id="cv-appointment"', 'chapter-opening', 'Appointments', '1998–present', 'Professor Emeritus', 'University of Khartoum',
                'id="cv-achievement"', 'chapter-opening', 'Achievements', 'class="ledger__years">2005<', 'Fellow of the Academy', 'Sudanese Academy of Sciences',
            ], false)
            ->assertDontSee('2 entries')
            ->assertDontSee('1 entry')
            ->assertDontSee('cv-leadership', false)
            ->assertDontSee('cv-project', false)
            ->assertDontSee('Draft dean post')
            ->assertDontSee('The curriculum vitae is being compiled');

        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, 'chapter-opening__rule'), 'Only the page title keeps its brass rule');
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'data-rise-group'));
        $this->assertSame(3, substr_count($html, 'class="ledger__organisation"'), 'The empty organisation is not rendered');
        $this->assertStringNotContainsString('class="ledger__description"></p>', $html, 'Empty descriptions are not rendered');
    }

    #[Test]
    public function it_never_offers_the_cv_as_a_download_or_print(): void
    {
        // Fixed text: random job titles ("Job Printer") would trip the pattern below.
        CvEntry::factory()->published()->count(3)->create([
            'title' => 'Lecturer in Agronomy', 'organisation' => 'University of Khartoum', 'role_description' => 'Taught crop physiology.',
        ]);

        $html = $this->get(route('cv'))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/download|print|\.pdf|\.docx/i', strip_tags($html));
        $this->assertStringNotContainsString(' download', $html);
        $this->assertStringNotContainsString('window.print', $html);
    }

    #[Test]
    public function the_print_stylesheet_hides_the_cv_and_prints_only_a_notice(): void
    {
        CvEntry::factory()->published()->create(['title' => 'Lecturer in Agronomy']);

        $this->get(route('cv'))
            ->assertOk()
            ->assertSeeInOrder(['<div class="cv-ledger">', 'Lecturer in Agronomy', '<p class="cv-print-notice">', 'to be read online only'], false);

        $css = (string) file_get_contents(resource_path('css/archive.css'));
        $print = substr($css, (int) strpos($css, '@media print'));

        $this->assertMatchesRegularExpression('/\.cv-ledger\s*\{\s*display:\s*none\s*!important;/', $print, 'Printing the CV page prints no CV');
        $this->assertMatchesRegularExpression('/\.cv-print-notice\s*\{\s*display:\s*none;/', $css, 'The notice is hidden on screen');
    }

    #[Test]
    public function the_cv_section_is_marked_current_in_the_navigation(): void
    {
        $html = $this->get(route('cv'))->assertOk()->getContent();

        preg_match_all('/<a href="([^"]+)"[^>]*aria-current="page"[^>]*>/', $html, $matches);

        $this->assertSame([route('cv')], array_values(array_unique($matches[1])));
    }
}
