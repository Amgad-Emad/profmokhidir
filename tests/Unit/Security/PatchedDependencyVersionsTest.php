<?php

namespace Tests\Unit\Security;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards against the lock file drifting back to package versions with known
 * security advisories (pen test finding 4). Each minimum is the first release
 * that fixes every advisory composer audit reported for that package.
 */
class PatchedDependencyVersionsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function patchedPackages(): array
    {
        return [
            'livewire authorize bypass (GHSA-mhf7-xp6r-6qrc)' => ['livewire/livewire', '4.4.8'],
            'laravel framework (CVE-2026-128083)' => ['laravel/framework', '13.40.0'],
            'symfony http-foundation host and proxy advisories' => ['symfony/http-foundation', '8.1.11'],
            'symfony http-kernel' => ['symfony/http-kernel', '8.1.12'],
            'symfony routing' => ['symfony/routing', '8.1.12'],
            'symfony mailer' => ['symfony/mailer', '8.1.12'],
            'symfony mime' => ['symfony/mime', '8.1.10'],
            'symfony serializer' => ['symfony/serializer', '8.1.12'],
            'webauthn library used by passkeys' => ['web-auth/webauthn-lib', '5.3.13'],
        ];
    }

    #[DataProvider('patchedPackages')]
    public function test_installed_package_is_at_or_above_the_patched_release(string $package, string $minimum): void
    {
        $this->assertTrue(InstalledVersions::isInstalled($package), "{$package} is not installed.");

        $installed = ltrim((string) InstalledVersions::getPrettyVersion($package), 'v');

        $this->assertTrue(
            version_compare($installed, $minimum, '>='),
            "{$package} {$installed} is older than the patched release {$minimum}."
        );
    }
}
