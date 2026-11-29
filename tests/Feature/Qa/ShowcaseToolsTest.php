<?php

namespace Tests\Feature\Qa;

use App\Constants\SettingKeys;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The showcase capture tools (tools/showcase) run outside the test suite, so a
 * removed setting or screen field only shows up there when a capture fails.
 * These checks keep the set-up script and the admin journey on live settings,
 * and the client-facing copy in line with the photography decision (every
 * photo in its original colours).
 */
class ShowcaseToolsTest extends TestCase
{
    #[Test]
    public function the_setup_script_only_touches_settings_that_still_exist(): void
    {
        $source = (string) file_get_contents(base_path('tools/showcase/setup.php'));
        preg_match_all('/SettingKeys::([A-Z][A-Z0-9_]*)/', $source, $matches);

        $this->assertNotEmpty($matches[1]);

        foreach (array_unique($matches[1]) as $name) {
            $constant = SettingKeys::class.'::'.$name;
            $this->assertTrue(defined($constant), "tools/showcase/setup.php uses SettingKeys::{$name}, which no longer exists");
            $this->assertContains(constant($constant), SettingKeys::all(), "tools/showcase/setup.php uses SettingKeys::{$name}, which is not a live setting");
        }
    }

    #[Test]
    public function the_admin_settings_step_fills_only_fields_the_settings_screen_has(): void
    {
        app()->setLocale('en');
        $source = (string) file_get_contents(base_path('tools/showcase/journeys/admin.mjs'));

        $this->assertSame(1, preg_match("/step\(J, 'settings'.*?\n    \}\);/s", $source, $step), 'The admin journey has no settings step');
        preg_match_all("/getByLabel\('([^']+)'\)/", $step[0], $labels);

        $this->assertNotEmpty($labels[1], 'The settings step should fill a field before saving');
        foreach ($labels[1] as $label) {
            $this->assertContains($label, SettingKeys::labels(), "The admin journey fills \"{$label}\", which Site settings no longer has");
        }
    }

    #[Test]
    public function client_facing_copy_no_longer_promises_a_photo_filter(): void
    {
        $files = [base_path('README.md'), ...File::glob(base_path('tools/showcase/content/*.mjs'))];

        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/duotone|monochrome/i', $text, basename($file).' still describes the retired photo treatments');
        }
    }
}
