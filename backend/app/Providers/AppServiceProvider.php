<?php

namespace App\Providers;

use App\Models\User;
use App\Support\AccountLinks;
use App\Support\EmailKey;
use App\Support\SessionPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Asking for a reset email is limited by origin and by address, whether or not
        // an account exists, so nobody's inbox can be flooded.
        RateLimiter::for('reset-requests', function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perHour(20)->by('address:' . $request->ip()),
                Limit::perMinutes(15, 3)->by('email:' . EmailKey::for(is_string($email) ? $email : '')),
            ];
        });

        // Using an emailed link (password reset, administrator activation).
        RateLimiter::for('account-links', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Sign-in sessions expire; applied to every token on every request.
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid) => $isValid && SessionPolicy::allows($token)
        );

        // From configuration, never from the request's Host header.
        ResetPassword::createUrlUsing(fn (User $user, #[\SensitiveParameter] string $token) => AccountLinks::to(
            'reset-password',
            ['token' => $token, 'email' => $user->getEmailForPasswordReset()],
        ));

        // Compatibility for older MySQL/MariaDB setups (common on shared hosting)
        // where utf8mb4 indexes with 255-length strings can exceed key limits.
        Schema::defaultStringLength(191);
    }
}
