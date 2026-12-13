<?php

namespace Tests\Unit\Design;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The image card of the edit screens lays itself out by its own width, so beside the page
 * preview (a narrow column on a wide screen) none of its fields run past the edge.
 */
class ImageCardLayoutTest extends TestCase
{
    #[Test]
    public function the_card_follows_its_own_width_and_never_the_screens(): void
    {
        $css = (string) file_get_contents(resource_path('css/admin.css'));
        $view = (string) file_get_contents(resource_path('views/components/admin/image-grid.blade.php'));

        $this->assertStringContainsString('container: image-card / inline-size;', $css);
        $this->assertStringContainsString('@container image-card (min-width: 44rem)', $css);
        $this->assertStringContainsString('class="image-card"', $view);
        $this->assertStringNotContainsString('lg:grid-cols', $view);
    }

    #[Test]
    public function the_thumbnail_shows_the_whole_picture(): void
    {
        $this->assertMatchesRegularExpression('/\.image-card__thumb \{[^}]*object-fit: contain;/', (string) file_get_contents(resource_path('css/admin.css')));
    }
}
