<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * routes/console.php holds only the site's own schedule: the Laravel skeleton's
 * sample "inspire" command is gone, and the site's commands are still there.
 */
class ConsoleCommandsTest extends TestCase
{
    #[Test]
    public function the_skeleton_sample_command_is_not_registered(): void
    {
        $this->assertArrayNotHasKey('inspire', Artisan::all());
    }

    #[Test]
    public function the_site_commands_are_still_registered(): void
    {
        $commands = Artisan::all();

        $this->assertArrayHasKey('chat:prune-uploads', $commands);
        $this->assertArrayHasKey('analytics:update-geoip', $commands);
    }
}
