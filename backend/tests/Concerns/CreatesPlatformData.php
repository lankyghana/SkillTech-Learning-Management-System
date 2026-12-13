<?php

namespace Tests\Concerns;

use App\Mail\AdminActivation;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

trait CreatesPlatformData
{
    protected const SECRET = 'test_secret_key';

    protected function configurePaystack(): void
    {
        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '20');
        Setting::setValue('payment_active_gateway', 'paystack');
        Setting::setValue('paystack_secret_key', self::SECRET);
    }

    /** Email delivery as configured on a working server, with every message captured. */
    protected function enableAccountEmails(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.from.address' => 'no-reply@example.test',
            'app.frontend_url' => 'https://app.example.test',
        ]);
        Mail::fake();
    }

    /** The token in the most recent activation email to this address. */
    protected function activationToken(string $email): string
    {
        $mail = Mail::sent(AdminActivation::class, fn (AdminActivation $mail) => $mail->hasTo($email))->last();
        $this->assertNotNull($mail, "No activation email was sent to {$email}.");
        parse_str((string) parse_url($mail->activationUrl, PHP_URL_FRAGMENT), $values);

        return $values['token'];
    }

    protected function activate(string $token, string $password = 'Fresh-Admin-Pass-1')
    {
        return $this->asGuest()->postJson('/api/admin-invitations/accept', [
            'token' => $token, 'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    /**
     * Send the next request the way a browser does: with a real bearer token and the
     * application's default guard, not Sanctum::actingAs() (which swaps the default guard
     * and hides authentication problems on routes without auth middleware).
     */
    protected function withBearer(User $user): static
    {
        $this->resetAuthentication();

        return $this->withToken($user->createToken('auth_token')->plainTextToken);
    }

    protected function asGuest(): static
    {
        $this->resetAuthentication();

        return $this->withoutToken();
    }

    private function resetAuthentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
    }

    protected function makeUser(string $role = 'student', array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role),
            'email' => $role . '-' . Str::random(10) . '@example.com',
            'password' => 'password1',
            'role' => $role,
            'status' => 'active',
            'has_active_enrollment' => true,
        ], $overrides));
    }

    protected function makeCourse(?User $instructor = null, array $overrides = []): Course
    {
        $instructor ??= $this->makeUser('instructor');

        return Course::create(array_merge([
            // Titles must differ: duplicate titles collide on the unique slug (known defect BUG-04).
            'title' => 'Course ' . Str::random(10),
            'description' => 'Test description',
            'instructor_id' => $instructor->id,
            'price' => 100,
            'currency' => 'GHS',
            'duration_weeks' => 4,
            'start_date' => now()->subDay(),
            'status' => 'published',
            'published' => true,
        ], $overrides));
    }

    protected function makeEnrollment(User $student, Course $course, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        DB::table('enrollments')->insert(array_merge([
            'id' => $id,
            'student_id' => $student->id,
            'course_id' => (string) $course->id,
            'enrolled_at' => now(),
            'payment_status' => 'paid',
            'amount_paid' => 100,
            'total_price' => 100,
            'balance_due' => 0,
            'payment_deadline' => null,
            'access_locked' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return $id;
    }

    protected function makePayment(User $student, Course $course, array $overrides = []): Payment
    {
        $reference = (string) Str::uuid();
        $attributes = array_merge([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'course_id' => (string) $course->id,
            'amount' => 100.0,
            'amount_minor' => 10000,
            'currency' => 'GHS',
            'status' => 'pending',
            'gateway' => 'paystack',
            'payment_method' => 'paystack',
            'reference' => $reference,
            'paystack_reference' => $reference,
            'payment_type' => 'full',
        ], $overrides);

        $payment = new Payment;
        foreach ($attributes as $key => $value) {
            $payment->{$key} = $value;
        }
        $payment->save();

        return $payment;
    }

    protected function fakeVerify(string $status = 'success', int $amountMinor = 10000, string $currency = 'GHS'): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => ['status' => $status, 'amount' => $amountMinor, 'currency' => $currency],
            ], 200),
        ]);
    }

    protected function fakeInitialize(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.example/session'],
            ], 200),
        ]);
    }

    protected function sendPaystackWebhook(string $reference)
    {
        $payload = json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);

        $this->resetAuthentication();

        return $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, self::SECRET),
        ], $payload);
    }

    protected function makeAssignment(?Course $course, User $creator, array $overrides = []): Assignment
    {
        return Assignment::create(array_merge([
            'course_id' => $course?->id,
            'title' => 'Assignment ' . Str::random(6),
            'instructions' => 'Do the work.',
            // Published unless a test says otherwise: students cannot see drafts (#69).
            'status' => Assignment::STATUS_PUBLISHED,
            'created_by' => $creator->id,
        ], $overrides));
    }

    protected function makeSubmission(Assignment $assignment, User $student): Submission
    {
        return Submission::create([
            'assignment_id' => $assignment->id,
            'user_id' => $student->id,
            'body' => 'Private student work',
            'submitted_at' => now(),
        ]);
    }
}
