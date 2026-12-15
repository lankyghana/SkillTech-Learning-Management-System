<?php

namespace App\Providers;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Submission;
use App\Models\User;
use App\Policies\AssignmentPolicy;
use App\Policies\CoursePolicy;
use App\Policies\EnrollmentPolicy;
use App\Policies\SubmissionPolicy;
use App\Support\AccountLinks;
use App\Support\EmailKey;
use App\Support\EnrollmentAccess\InstallmentEligibilityContract;
use App\Support\EnrollmentAccess\NoInstallmentRestrictions;
use App\Support\RetryingRateLimiter;
use App\Support\SessionPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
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
        $this->app->bind(InstallmentEligibilityContract::class, NoInstallmentRestrictions::class);

        // "extend", because the framework binds its own limiter only when it is first asked for.
        $this->app->extend(CacheRateLimiter::class, fn ($limiter, $app) => new RetryingRateLimiter(
            $app->make('cache')->driver($app['config']->get('cache.limiter'))
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('security.force_https')) {
            URL::forceScheme('https');
        }

        Gate::policy(Course::class, CoursePolicy::class);
        Gate::policy(Assignment::class, AssignmentPolicy::class);
        Gate::policy(Submission::class, SubmissionPolicy::class);
        Gate::policy(Enrollment::class, EnrollmentPolicy::class);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('downloads', function (Request $request) {
            $limits = config('downloads.per_minute');

            // A user id in the address counts only when the signature proves we put it there,
            // so nobody can use up another user's allowance.
            $userId = $request->query->has('signature')
                ? ($request->hasValidRelativeSignature() ? $request->query('user') : null)
                : $request->user('sanctum')?->id;

            // The address limit is last, so requests already refused do not count towards it.
            return [
                $userId
                    ? Limit::perMinute($limits['user'])->by('user:' . $userId)
                    : Limit::perMinute($limits['anonymous'])->by('anonymous:' . $request->ip()),
                Limit::perMinute($limits['address'])->by('address:' . $request->ip()),
            ];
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

        // Asking for a verification email: limited by origin, and by account or address.
        RateLimiter::for('verification-requests', function (Request $request) {
            $user = $request->user('sanctum');
            $email = $request->input('email');

            return [
                Limit::perHour(20)->by('address:' . $request->ip()),
                Limit::perMinutes(15, 3)->by($user
                    ? 'user:' . $user->id
                    : 'email:' . EmailKey::for(is_string($email) ? $email : '')),
            ];
        });

        // Using an emailed link (password reset, administrator activation, email verification).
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

        // Registration only. Sign-in is limited by LoginThrottle, and reset requests by 'reset-requests'.
        RateLimiter::for('auth', function (Request $request) {
            // This runs before validation, so the email may be missing or not be text.
            $email = $request->input('email');
            $identity = (is_string($email) ? strtolower($email) : '') . '|' . $request->ip();

            return Limit::perMinute(5)->by($identity);
        });

        // Changing a password asks for the current one, so it is limited like sign-in: someone holding a
        // stolen token must not be able to guess it. Limited per account; the route needs a token.
        RateLimiter::for('password-change', function (Request $request) {
            return Limit::perMinutes(15, 5)->by($request->user('sanctum')?->id ?: $request->ip());
        });

        RateLimiter::for('payments', function (Request $request) {
            // The payment routes are public, so the Sanctum guard has to be asked explicitly.
            // Without it, every signed-in student behind one address would share the allowance.
            return Limit::perMinute(10)->by($request->user('sanctum')?->id ?: $request->ip());
        });

        RateLimiter::for('webhooks', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Compatibility for older MySQL/MariaDB setups (common on shared hosting)
        // where utf8mb4 indexes with 255-length strings can exceed key limits.
        Schema::defaultStringLength(191);
    }
}
