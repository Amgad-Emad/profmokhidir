<?php

namespace Tests\Unit\Design;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The save bar keeps one place: the room below it while it sticks is the room the page
 * leaves below it at the end, so it never moves up when the scroll reaches the bottom.
 */
class SaveBarLayoutTest extends TestCase
{
    #[Test]
    public function the_bar_and_the_page_share_one_room_below(): void
    {
        $css = (string) file_get_contents(resource_path('css/admin.css'));

        $this->assertMatchesRegularExpression('/\n\.admin-main:has\(\.save-bar\) \{[^}]*padding-bottom: var\(--save-bar-room\);/', $css, 'Unlayered, so it wins over the padding utility on <main>');
        $this->assertMatchesRegularExpression('/\.save-bar \{[^}]*bottom: var\(--save-bar-room, 0px\);/', $css);
    }
}
