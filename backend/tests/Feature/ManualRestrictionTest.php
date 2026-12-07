<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class ManualRestrictionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        Mail::fake();
        $this->fakeVerify();
    }

    private function pay($student, $course, float $amount, string $type = 'full'): void
    {
        $payment = $this->makePayment($student, $course, [
            'amount' => $amount,
            'amount_minor' => (int) round($amount * 100),
            'payment_type' => $type,
        ]);

        // The faked provider reports 10000 minor units, which covers every amount used here.
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])
            ->assertOk();
    }

    public function test_full_payment_does_not_remove_a_manual_restriction(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, [
            'payment_status' => 'pending',
            'amount_paid' => 0,
            'balance_due' => 100,
            'access_locked' => true,
        ]);

        $this->pay($student, $course, 100);

        $this->assertDatabaseHas('enrollments', [
            'student_id' => $student->id,
            'payment_status' => 'paid',
            'balance_due' => 0.0,
            'access_locked' => true,
        ]);

        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCESS_RESTRICTED');
    }

    public function test_overdue_block_is_derived_and_released_without_writing_the_manual_flag(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();

        // Partial first payment after the deadline (course already started).
        $this->pay($student, $course, 20, 'enrollment_fee');

        $this->assertDatabaseHas('enrollments', ['student_id' => $student->id, 'access_locked' => false]);
        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")
            ->assertForbidden()
            ->assertJsonPath('code', 'OUTSTANDING_BALANCE')
            ->assertJsonPath('manually_restricted', false);
        $this->withBearer($student)->getJson("/api/courses/{$course->id}/balance-summary")
            ->assertOk()
            ->assertJsonPath('access_locked', true)
            ->assertJsonPath('manually_restricted', false);

        $this->pay($student, $course, 80);

        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")->assertOk();
    }

    public function test_overdue_student_with_a_manual_restriction_is_told_both(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, [
            'payment_status' => 'pending',
            'amount_paid' => 20,
            'balance_due' => 80,
            'payment_deadline' => now()->subDay(),
            'access_locked' => true,
        ]);

        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")
            ->assertForbidden()
            ->assertJsonPath('code', 'OUTSTANDING_BALANCE')
            ->assertJsonPath('manually_restricted', true);
    }

    public function test_payment_does_not_lift_an_account_restriction(): void
    {
        $student = $this->makeUser('student', ['status' => 'suspended', 'has_active_enrollment' => false]);
        $course = $this->makeCourse();
        $payment = $this->makePayment($student, $course);

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        // The money is recorded, but the administrative status is untouched.
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'successful']);
        $this->assertSame('suspended', $student->fresh()->status);
        $this->withBearer($student)->getJson('/api/student/courses')->assertForbidden();
    }

    public function test_payment_still_activates_a_pending_student(): void
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame('active', $student->fresh()->status);
        $this->assertTrue($student->fresh()->has_active_enrollment);
    }
}
