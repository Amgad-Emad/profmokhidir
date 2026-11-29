<?php

namespace Tests\Feature\Account;

use App\Constants\AdminNavigation;
use App\Constants\AuthStatus;
use App\Models\User;
use App\Notifications\EmailAddressChanged;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccountPageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function guests_and_unverified_users_cannot_open_the_account_page(): void
    {
        $this->get(route(AdminNavigation::ACCOUNT_ROUTE))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->unverified()->create())
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertRedirect(route('verification.notice'));
    }

    #[Test]
    public function staff_see_the_page_inside_the_admin_layout_and_members_inside_the_public_one(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertOk()
            ->assertViewIs('account.show')
            ->assertSee('Your account')
            ->assertSee('id="admin-sidebar"', false)
            ->assertSee('admin-nav-link--active" aria-current="page" data-nav-item="account"', false)
            ->assertSee(route('user-profile-information.update'))
            ->assertSee(route('user-password.update'));

        $this->actingAs(User::factory()->member()->create())
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertOk()
            ->assertDontSee('id="admin-sidebar"', false)
            ->assertDontSee('livewire', false)
            ->assertSee('Your account');
    }

    #[Test]
    public function the_user_can_change_their_name_and_email(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => '  New Name ', 'email' => 'New@Example.com', 'current_password' => 'password'])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', AuthStatus::PROFILE_UPDATED);

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertSame('new@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    #[Test]
    public function changing_the_email_without_the_current_password_is_refused_on_that_field(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'owner@example.com']);

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => $user->name, 'email' => 'attacker@example.net'])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHasErrorsIn('updateProfileInformation', ['current_password' => 'Enter your current password to change your email address.']);

        $this->assertSame('owner@example.com', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertNothingSent();

        // The message renders next to the profile form's own password field.
        $this->actingAs($user)
            ->followingRedirects()
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => $user->name, 'email' => 'attacker@example.net'])
            ->assertOk()
            ->assertSee('id="profile-current-password"', false)
            ->assertSee('Enter your current password to change your email address.');
    }

    #[Test]
    public function changing_the_email_with_a_wrong_password_is_refused(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'owner@example.com']);

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => $user->name, 'email' => 'attacker@example.net', 'current_password' => 'not-the-password'])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHasErrorsIn('updateProfileInformation', ['current_password' => 'The provided password does not match your current password.']);

        $this->assertSame('owner@example.com', $user->fresh()->email);
        Notification::assertNothingSent();
    }

    #[Test]
    public function the_previous_address_is_told_when_the_email_changes(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->arabic()->create(['name' => 'Owner', 'email' => 'owner@example.com']);

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => 'Owner', 'email' => 'Someone.New@Example.net', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();
        app()->setLocale('en');

        Notification::assertSentOnDemand(EmailAddressChanged::class, function (EmailAddressChanged $notification, array $channels, object $notifiable) {
            return $notifiable->routeNotificationFor('mail') === 'owner@example.com'
                && $notification->newEmail === 'someone.new@example.net'
                && $notification->name === 'Owner'
                && $notification->locale === 'ar';
        });
        Notification::assertSentOnDemandTimes(EmailAddressChanged::class, 1);
        // The new address still has to be verified.
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    #[Test]
    public function a_name_only_change_needs_no_password(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'owner@example.com']);

        // The same address typed with other case and spaces is not a change.
        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => 'Renamed Only', 'email' => ' Owner@Example.com '])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', AuthStatus::PROFILE_UPDATED);

        $this->assertSame('Renamed Only', $user->fresh()->name);
        $this->assertNotNull($user->fresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    #[Test]
    public function the_profile_form_explains_the_password_field_in_both_languages(): void
    {
        $this->actingAs(User::factory()->editor()->create())
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertOk()
            ->assertSee('data-profile-current-password', false)
            ->assertSee('Needed only to change your email address.');

        $this->actingAs(User::factory()->editor()->arabic()->create())
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertOk()
            ->assertSee('lang="ar" dir="rtl"', false)
            ->assertSee('data-profile-current-password', false)
            ->assertSee('مطلوبة فقط لتغيير بريدك الإلكتروني.')
            ->assertSee('كلمة المرور الحالية')
            ->assertDontSee('Needed only to change your email address.');
        app()->setLocale('en');
    }

    #[Test]
    public function keeping_the_same_email_does_not_require_reverification(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->put(route('user-profile-information.update'), ['name' => 'Renamed', 'email' => $user->email]);

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('Renamed', $user->fresh()->name);
        Notification::assertNothingSent();
    }

    #[Test]
    public function profile_validation_errors_are_shown_on_the_account_page(): void
    {
        $other = User::factory()->create();
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => '', 'email' => $other->email])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHasErrorsIn('updateProfileInformation', ['name', 'email']);

        // Follow the redirect in one go: the errors render next to their fields with an icon.
        $this->actingAs($user)
            ->followingRedirects()
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => '', 'email' => $other->email])
            ->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSee('Enter name.')
            ->assertSee('That email is already in use. Choose another.');
    }

    #[Test]
    public function the_user_can_change_their_password_with_the_current_one(): void
    {
        $user = User::factory()->editor()->create(['password' => 'old-password']);

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-password.update'), [
                'current_password' => 'wrong',
                'password' => 'a-brand-new-passphrase',
                'password_confirmation' => 'a-brand-new-passphrase',
            ])
            ->assertSessionHasErrorsIn('updatePassword', ['current_password']);

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-password.update'), [
                'current_password' => 'old-password',
                'password' => 'a-brand-new-passphrase',
                'password_confirmation' => 'a-brand-new-passphrase',
            ])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::PASSWORD_UPDATED);

        $this->assertTrue(Hash::check('a-brand-new-passphrase', $user->fresh()->password));
    }

    #[Test]
    public function two_factor_can_be_enabled_confirmed_and_disabled_from_the_account_page(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();

        $this->actingAs($user)->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSee('data-two-factor="off"', false)
            ->assertSee('Enable two-factor authentication');

        // Enabling needs a recently confirmed password.
        $this->actingAs($user)->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->post(route('two-factor.enable'))
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::TWO_FACTOR_ENABLED);

        $user->refresh();
        $this->assertNotNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertOk()
            ->assertSee('data-two-factor="pending"', false)
            ->assertSee('<svg', false)
            ->assertSee('data-setup-key', false)
            ->assertSee(route('two-factor.confirm'))
            ->assertSee('Cancel setup');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->post(route('two-factor.confirm'), ['code' => '000000'])
            ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code']);

        $code = app(Google2FA::class)->getCurrentOtp(decrypt($user->fresh()->two_factor_secret));

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->post(route('two-factor.confirm'), ['code' => $code])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::TWO_FACTOR_CONFIRMED);

        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertOk()
            ->assertSee('data-two-factor="confirmed"', false)
            ->assertSee('data-recovery-codes', false)
            ->assertSee($user->fresh()->recoveryCodes()[0])
            ->assertSee(route('two-factor.recovery-codes'))
            ->assertSee('Turn off two-factor authentication');

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->delete(route('two-factor.disable'))
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::TWO_FACTOR_DISABLED);

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    #[Test]
    public function an_admin_can_turn_on_two_factor_and_the_dashboard_card_goes_away(): void
    {
        $admin = User::factory()->admin()->withoutTwoFactor()->create();

        $this->actingAs($admin)->get(route(AdminNavigation::DASHBOARD_ROUTE))->assertOk()->assertSee('data-two-factor-card', false);

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post(route('two-factor.enable'));

        $code = app(Google2FA::class)->getCurrentOtp(decrypt($admin->fresh()->two_factor_secret));
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->post(route('two-factor.confirm'), ['code' => $code]);

        $this->actingAs($admin->fresh())->get(route(AdminNavigation::DASHBOARD_ROUTE))->assertOk()->assertDontSee('data-two-factor-card', false);
    }
}
