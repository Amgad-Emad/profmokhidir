<?php

namespace Tests\Unit\Services;

use App\Constants\AuditAction;
use App\Constants\CacheKeys;
use App\Constants\SettingKeys;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SettingServiceTest extends TestCase
{
    use RefreshDatabase;

    private SettingService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(SettingService::class);
    }

    #[Test]
    public function without_stored_values_the_notification_address_is_empty_and_the_mail_sender_comes_from_config(): void
    {
        $all = $this->service->all();

        $this->assertSame(SettingKeys::all(), array_keys($all));
        $this->assertNull($all[SettingKeys::NOTIFICATION_EMAIL]);
        $this->assertNull($this->service->notificationAddress());
        $this->assertSame(config('mail.from.address'), $this->service->mailSender()['address']);
        $this->assertSame(config('mail.from.name'), $this->service->mailSender()['name']);
        $this->assertSame($this->service->defaults(), $all);
    }

    #[Test]
    public function update_stores_trimmed_values_lower_cases_addresses_audits_the_change_and_flushes_the_cache(): void
    {
        $admin = User::factory()->admin()->create();
        $this->service->all();
        $this->assertTrue(Cache::has(CacheKeys::SETTINGS));

        $result = $this->service->update([
            SettingKeys::NOTIFICATION_EMAIL => '  Notices@Example.com ',
            SettingKeys::MAIL_FROM_NAME => ' The Office ',
            SettingKeys::HIDDEN_SECTIONS => '',
        ], $admin);

        $this->assertSame('notices@example.com', $result[SettingKeys::NOTIFICATION_EMAIL]);
        $this->assertSame('The Office', $result[SettingKeys::MAIL_FROM_NAME]);
        $this->assertNull($result[SettingKeys::HIDDEN_SECTIONS]);
        $this->assertSame('notices@example.com', $this->service->notificationAddress());
        $this->assertDatabaseHas('settings', ['key' => SettingKeys::NOTIFICATION_EMAIL, 'value' => 'notices@example.com']);
        $this->assertDatabaseHas('settings', ['key' => SettingKeys::HIDDEN_SECTIONS, 'value' => null]);

        $log = $admin->auditLogs()->where('action', AuditAction::SETTINGS_UPDATED)->sole();
        $this->assertSame(['mail_from_name', 'notification_email'], array_keys($log->meta['changes']));
        $this->assertEquals(['from' => null, 'to' => 'notices@example.com'], $log->meta['changes'][SettingKeys::NOTIFICATION_EMAIL]);

        // Saving the same values again changes nothing and is not audited twice.
        $this->service->update([SettingKeys::NOTIFICATION_EMAIL => 'notices@example.com'], $admin);
        $this->assertSame(1, $admin->auditLogs()->where('action', AuditAction::SETTINGS_UPDATED)->count());
    }

    #[Test]
    public function the_stored_mail_sender_is_applied_to_the_running_configuration(): void
    {
        $this->service->update([SettingKeys::MAIL_FROM_NAME => 'The Office', SettingKeys::MAIL_FROM_ADDRESS => 'Office@ProfMokhidir.com']);

        $this->assertSame('office@profmokhidir.com', config('mail.from.address'));
        $this->assertSame('The Office', config('mail.from.name'));

        // Clearing the sender falls back to the configured default again.
        $this->service->update([SettingKeys::MAIL_FROM_NAME => '', SettingKeys::MAIL_FROM_ADDRESS => '']);
        $defaults = $this->service->defaults();
        $this->assertSame($defaults[SettingKeys::MAIL_FROM_ADDRESS], $this->service->mailSender()['address']);
        $this->assertNotSame('office@profmokhidir.com', $defaults[SettingKeys::MAIL_FROM_ADDRESS]);
    }

    #[Test]
    public function a_stored_sender_is_applied_when_the_mailer_is_first_resolved(): void
    {
        Setting::factory()->mailSender('Stored Sender', 'stored@profmokhidir.com')->create();
        $this->app->forgetInstance('mail.manager');

        $this->app->make('mail.manager');

        $this->assertSame('stored@profmokhidir.com', config('mail.from.address'));
        $this->assertSame('Stored Sender', config('mail.from.name'));
    }

    #[Test]
    public function seed_defaults_only_fills_keys_that_were_never_stored(): void
    {
        Setting::factory()->notificationEmail('kept@example.com')->create();

        $this->service->seedDefaults([SettingKeys::NOTIFICATION_EMAIL => 'seed@example.com', SettingKeys::MAIL_FROM_NAME => 'Seeded Sender']);

        $this->assertSame('kept@example.com', $this->service->get(SettingKeys::NOTIFICATION_EMAIL));
        $this->assertSame('Seeded Sender', $this->service->get(SettingKeys::MAIL_FROM_NAME));
    }

    #[Test]
    public function the_old_site_wide_contact_keys_are_no_longer_settings_and_their_stored_rows_are_left_alone(): void
    {
        $old = [SettingKeys::CONTACT_EMAIL, SettingKeys::CONTACT_PHONE, SettingKeys::CONTACT_ADDRESS];

        // Rows stored before the About page took over the contact details.
        foreach ($old as $key) {
            Setting::query()->create(['key' => $key, 'value' => 'old '.$key]);
        }
        $this->service->flushCache();

        $this->assertCount(9, SettingKeys::all());
        $this->assertFalse(method_exists(SettingKeys::class, 'retired'));
        $this->assertFalse(method_exists(SettingKeys::class, 'contact'));

        foreach ($old as $key) {
            $this->assertNotContains($key, SettingKeys::all());
            $this->assertFalse(SettingKeys::isValid($key));
            $this->assertArrayNotHasKey($key, SettingKeys::labels());
            $this->assertArrayNotHasKey($key, $this->service->defaults());
            $this->assertArrayNotHasKey($key, $this->service->all());
        }

        // Seeding stores none of them, and saving other settings keeps the old rows as they were.
        $this->seed(SettingSeeder::class);
        $this->service->update([SettingKeys::NOTIFICATION_EMAIL => 'notices@example.com']);

        foreach ($old as $key) {
            $this->assertDatabaseHas('settings', ['key' => $key, 'value' => 'old '.$key]);
        }
        $this->assertSame(count(SettingKeys::all()) + count($old), Setting::query()->count());

        // Nothing can write them through the service any more.
        $this->expectException(InvalidArgumentException::class);
        $this->service->update([SettingKeys::CONTACT_EMAIL => 'office@example.com']);
    }

    #[Test]
    public function unknown_keys_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->update(['theme' => 'dark']);
    }
}
