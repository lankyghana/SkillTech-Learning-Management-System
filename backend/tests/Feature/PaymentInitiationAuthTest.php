<?php

namespace Tests\Feature;

use App\Models\EnrollmentIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class PaymentInitiationAuthTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const URL = '/api/payments/initiate';

    private array $origin = ['Origin' => 'http://localhost:5173'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        $this->fakeInitialize();
    }

    private function owing(): array
    {
        return [
            'payment_status' => 'pending',
            'amount_paid' => 20,
            'balance_due' => 80,
            'payment_deadline' => now()->subHour(),
        ];
    }

    public function test_student_with_a_bearer_token_can_pay_a_balance_and_stays_signed_in(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing());
        $token = $student->createToken('auth_token')->plainTextToken;

        $this->asGuest()->withToken($token)->postJson(self::URL, [
            'course_id' => (string) $course->id,
            'payment_type' => 'balance',
        ], $this->origin)->assertOk()->assertJsonPath('payment_url', 'https://checkout.paystack.example/session');

        $this->assertDatabaseHas('payments', [
            'student_id' => $student->id,
            'course_id' => (string) $course->id,
            'amount' => 80.0,
            'status' => 'pending',
        ]);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertOk()->assertJsonPath('id', $student->id);
    }

    /** @return array<string, array{bool, string}> */
    public static function providerFailures(): array
    {
        return [
            'refuses the checkout' => [false, 'Unable to initialize payment.'],
            'cannot be reached' => [true, 'Unable to reach the payment provider.'],
        ];
    }

    #[DataProvider('providerFailures')]
    public function test_a_checkout_that_cannot_start_leaves_the_earlier_one_pending(bool $unreachable, string $message): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing());
        $earlier = $this->makePayment($student, $course, ['amount' => 80, 'amount_minor' => 8000]);
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['https://api.paystack.co/*' => $unreachable ? Http::failedConnection() : Http::response([], 500)]);

        $this->withBearer($student)->postJson(self::URL, [
            'course_id' => (string) $course->id,
            'payment_type' => 'balance',
        ], $this->origin)->assertStatus(502)->assertExactJson(['message' => $message]);

        $this->assertSame('pending', $earlier->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_request_without_token_or_intent_is_rejected(): void
    {
        $course = $this->makeCourse();

        $this->asGuest()->postJson(self::URL, ['course_id' => (string) $course->id], $this->origin)
            ->assertStatus(401);

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_request_with_an_invalid_token_is_rejected(): void
    {
        $course = $this->makeCourse();

        $this->asGuest()->withToken('999|not-a-real-token')
            ->postJson(self::URL, ['course_id' => (string) $course->id], $this->origin)
            ->assertStatus(401);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_guest_checkout_with_an_enrollment_intent_still_works(): void
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $course = $this->makeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        $this->asGuest()->postJson(self::URL, [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ], $this->origin)->assertOk();

        $this->assertDatabaseHas('payments', ['student_id' => $student->id, 'amount' => 20.0]);
    }

    public function test_signed_in_student_cannot_use_another_students_enrollment_intent(): void
    {
        $attacker = $this->makeUser();
        $victim = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $course = $this->makeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $victim->id, 'state' => 'awaiting_course']);

        $this->withBearer($attacker)->postJson(self::URL, [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ], $this->origin)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MISMATCH');

        $this->assertDatabaseCount('payments', 0);
    }

    /** @return array<string, array{string}> */
    public static function deadTokens(): array
    {
        return ['signed out' => ['revoked'], 'past its lifetime' => ['expired'], 'never issued' => ['unknown']];
    }

    #[DataProvider('deadTokens')]
    public function test_a_leftover_token_that_no_longer_works_does_not_block_guest_checkout(string $state): void
    {
        $previous = $this->makeUser();
        $token = $previous->createToken('auth_token');
        match ($state) {
            'revoked' => $token->accessToken->delete(),
            'expired' => $token->accessToken->forceFill(['created_at' => now()->subDays(31)])->save(),
            'unknown' => null,
        };
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $course = $this->makeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        $this->asGuest()->withToken($state === 'unknown' ? '999|not-a-real-token' : $token->plainTextToken)
            ->postJson(self::URL, [
                'enrollment_intent_id' => (string) $intent->id,
                'course_id' => (string) $course->id,
            ], $this->origin)->assertOk();

        $this->assertDatabaseHas('payments', ['student_id' => $student->id]);
        $this->assertDatabaseMissing('payments', ['student_id' => $previous->id]);
    }

    public function test_student_cannot_pay_a_balance_that_belongs_to_someone_else(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($owner, $course, $this->owing());

        $this->withBearer($other)->postJson(self::URL, [
            'course_id' => (string) $course->id,
            'payment_type' => 'balance',
        ], $this->origin)->assertStatus(422);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_enrolled_student_is_not_charged_the_enrollment_fee_again(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing());

        $this->withBearer($student)->postJson(self::URL, ['course_id' => (string) $course->id], $this->origin)
            ->assertStatus(422)
            ->assertJsonPath('code', 'ALREADY_ENROLLED');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_signed_in_student_can_start_payment_for_a_second_course(): void
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->makeCourse());
        $second = $this->makeCourse();

        $this->withBearer($student)->postJson(self::URL, ['course_id' => (string) $second->id], $this->origin)
            ->assertOk();

        $this->assertDatabaseHas('payments', ['student_id' => $student->id, 'course_id' => (string) $second->id]);
    }

    public function test_instructors_and_admins_cannot_make_student_payments(): void
    {
        $course = $this->makeCourse();

        foreach (['instructor', 'admin'] as $role) {
            $this->withBearer($this->makeUser($role))
                ->postJson(self::URL, ['course_id' => (string) $course->id], $this->origin)
                ->assertForbidden();
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_restricted_account_cannot_pay_and_its_status_is_not_changed(): void
    {
        $course = $this->makeCourse();
        $signedIn = $this->makeUser('student', ['status' => 'suspended']);
        $this->makeEnrollment($signedIn, $course, $this->owing());

        $this->withBearer($signedIn)->postJson(self::URL, [
            'course_id' => (string) $course->id,
            'payment_type' => 'balance',
        ], $this->origin)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $guest = $this->makeUser('student', ['status' => 'suspended', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['user_id' => $guest->id, 'state' => 'awaiting_course']);

        $this->asGuest()->postJson(self::URL, [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ], $this->origin)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->assertSame('suspended', $guest->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
    }
}
