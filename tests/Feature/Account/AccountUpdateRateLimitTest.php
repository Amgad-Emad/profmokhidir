<?php

namespace Tests\Feature\Account;

use App\Constants\AdminNavigation;
use App\Constants\AuthStatus;
use App\Constants\RateLimits;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The account page's forms check the current password (an email change, a new
 * password), so they are throttled per account and address: a hijacked session
 * cannot guess the password there (review: no throttle on the current-password check).
 */
class AccountUpdateRateLimitTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function both_fortify_account_routes_carry_the_account_update_throttle(): void
    {
        foreach (RateLimits::ACCOUNT_UPDATE_ROUTES as $name) {
            $route = app('router')->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertContains('throttle:'.RateLimits::ACCOUNT_UPDATE, $route->middleware(), $name);
            $this->assertContains(ThrottleRequests::class.':'.RateLimits::ACCOUNT_UPDATE, app('router')->gatherRouteMiddleware($route), $name);
        }
    }

    #[Test]
    public function the_sixth_guess_on_the_confirm_password_screen_is_throttled(): void
    {
        $user = User::factory()->create();

        for ($i = 1; $i <= RateLimits::ACCOUNT_UPDATE_PER_MINUTE; $i++) {
            $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'guess-'.$i])->assertStatus(302);
        }

        $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'password'])->assertStatus(429);
    }

    #[Test]
    public function the_sixth_current_password_guess_on_the_profile_form_is_throttled(): void
    {
        Notification::fake();
        $user = User::factory()->editor()->create(['email' => 'owner@example.com']);

        for ($i = 0; $i < RateLimits::ACCOUNT_UPDATE_PER_MINUTE; $i++) {
            $this->actingAs($user)
                ->from(route(AdminNavigation::ACCOUNT_ROUTE))
                ->put(route('user-profile-information.update'), ['name' => $user->name, 'email' => 'attacker@example.net', 'current_password' => 'guess-'.$i])
                ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
                ->assertSessionHasErrorsIn('updateProfileInformation', ['current_password']);
        }

        // Even the right password is refused until the minute is up.
        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => $user->name, 'email' => 'attacker@example.net', 'current_password' => 'password'])
            ->assertStatus(429);

        $this->assertSame('owner@example.com', $user->fresh()->email);
    }

    #[Test]
    public function the_password_form_shares_the_limit_and_its_sixth_attempt_is_throttled(): void
    {
        $user = User::factory()->editor()->create(['password' => 'old-password']);

        for ($i = 0; $i < RateLimits::ACCOUNT_UPDATE_PER_MINUTE; $i++) {
            $route = $i % 2 === 0 ? 'user-password.update' : 'user-profile-information.update';

            $this->actingAs($user)
                ->from(route(AdminNavigation::ACCOUNT_ROUTE))
                ->put(route($route), [
                    'name' => $user->name,
                    'email' => 'someone@example.net',
                    'current_password' => 'guess-'.$i,
                    'password' => 'a-brand-new-passphrase',
                    'password_confirmation' => 'a-brand-new-passphrase',
                ])
                ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE));
        }

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-password.update'), [
                'current_password' => 'old-password',
                'password' => 'a-brand-new-passphrase',
                'password_confirmation' => 'a-brand-new-passphrase',
            ])
            ->assertStatus(429);

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    #[Test]
    public function normal_use_within_the_limit_still_works_and_another_account_is_not_affected(): void
    {
        $user = User::factory()->editor()->create(['password' => 'old-password']);
        $other = User::factory()->editor()->create();

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => 'Renamed', 'email' => $user->email])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::PROFILE_UPDATED);

        $this->actingAs($user)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-password.update'), [
                'current_password' => 'old-password',
                'password' => 'a-brand-new-passphrase',
                'password_confirmation' => 'a-brand-new-passphrase',
            ])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::PASSWORD_UPDATED);

        $this->assertSame('Renamed', $user->fresh()->name);
        $this->assertTrue(Hash::check('a-brand-new-passphrase', $user->fresh()->password));

        // The account uses up the rest of its tries; another account on the same address is left alone.
        for ($i = 2; $i < RateLimits::ACCOUNT_UPDATE_PER_MINUTE; $i++) {
            $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'Renamed', 'email' => $user->email])->assertRedirect();
        }

        $this->actingAs($user)->put(route('user-profile-information.update'), ['name' => 'Renamed', 'email' => $user->email])->assertStatus(429);

        $this->actingAs($other)
            ->from(route(AdminNavigation::ACCOUNT_ROUTE))
            ->put(route('user-profile-information.update'), ['name' => 'Other Renamed', 'email' => $other->email])
            ->assertRedirect(route(AdminNavigation::ACCOUNT_ROUTE))
            ->assertSessionHas('status', AuthStatus::PROFILE_UPDATED);

        $this->assertSame('Other Renamed', $other->fresh()->name);
    }
}
