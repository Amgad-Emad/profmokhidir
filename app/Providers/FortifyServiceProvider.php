<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Constants\AuthStatus;
use App\Constants\RateLimits;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\VerifyEmailResponse;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\VerifyEmailResponse as VerifyEmailResponseContract;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Staff land on the dashboard, community members on the community page.
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->singleton(VerifyEmailResponseContract::class, VerifyEmailResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Our own Blade views under resources/views/auth (no starter kit).
        Fortify::viewPrefix('auth.');

        // Credentials are checked as usual, then a deactivated account is refused.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = app(UserRepositoryInterface::class)->findByEmail((string) $request->input(Fortify::username()));

            if ($user === null || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null;
            }

            if (! $user->isActive()) {
                throw ValidationException::withMessages([Fortify::username() => (string) AuthStatus::message(AuthStatus::ACCOUNT_DEACTIVATED)]);
            }

            return $user;
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // The account forms check the current password; a few tries a minute per account and address.
        RateLimiter::for(RateLimits::ACCOUNT_UPDATE, function (Request $request) {
            return Limit::perMinute(RateLimits::ACCOUNT_UPDATE_PER_MINUTE)->by($request->user()?->getAuthIdentifier().'|'.$request->ip());
        });

        // Fortify's 'limiters' config covers only its sign-in routes, so the throttle is added to
        // its account routes once every route is registered (a route cache already holds it).
        $this->app->booted(function (): void {
            $routes = $this->app['router']->getRoutes();
            $routes->refreshNameLookups();
            $throttle = 'throttle:'.RateLimits::ACCOUNT_UPDATE;

            foreach (RateLimits::ACCOUNT_UPDATE_ROUTES as $name) {
                $route = $routes->getByName($name);

                if ($route !== null && ! in_array($throttle, $route->middleware(), true)) {
                    $route->middleware($throttle);
                }
            }
        });
    }
}
