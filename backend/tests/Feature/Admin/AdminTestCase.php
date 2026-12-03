<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Base for the administrator API tests: an administrator signed in with a real bearer token,
 * a configured currency, and helpers that build students, courses and enrolments.
 */
abstract class AdminTestCase extends TestCase
{
    use CreatesPlatformData, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurePaystack();
        Setting::setValue('platform_currency', 'GHS');
        $this->admin = $this->makeUser('admin');
    }

    protected function asAdmin(): static
    {
        return $this->withBearer($this->admin);
    }

    /** A published course priced at 1,000.00 GHS unless told otherwise. */
    protected function priced(array $overrides = []): Course
    {
        return $this->makeCourse(null, array_merge(['price' => 1000, 'price_minor' => 100000, 'start_date' => now()->addMonth()], $overrides));
    }

    /** An enrolment as payment fulfilment would have left it, plus the status columns. */
    protected function enrolment(User $student, Course $course, array $overrides = []): string
    {
        return $this->makeEnrollment($student, $course, array_merge([
            'payment_status' => 'pending',
            'amount_paid' => 0,
            'total_price' => (float) $course->price,
            'balance_due' => (float) $course->price,
            'status' => 'active',
            'activated_at' => now(),
        ], $overrides));
    }

    protected function paid(User $student, Course $course, float $amount, array $overrides = []): void
    {
        $this->makePayment($student, $course, array_merge([
            'amount' => $amount,
            'amount_minor' => (int) round($amount * 100),
            'status' => 'successful',
            'verified_at' => now(),
        ], $overrides));
    }
}
