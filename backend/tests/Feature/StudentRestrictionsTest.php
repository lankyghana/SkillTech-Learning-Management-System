<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The student sees which courses are paused, why, and whether paying releases them (#63).
 */
class StudentRestrictionsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 09:00:00');
        $this->configurePaystack();
        Mail::fake();
        $this->fakeVerify();
    }

    private function restrictions($student)
    {
        return $this->withBearer($student)->getJson('/api/student/restrictions')->assertOk();
    }

    public function test_a_student_in_good_standing_is_not_restricted(): void
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->makeCourse(), ['balance_due' => 0]);
        // A balance that is not due yet does not pause anything.
        $this->makeEnrollment($student, $this->makeCourse(), ['balance_due' => 300, 'payment_deadline' => '2026-12-20 00:00:00']);

        $this->restrictions($student)
            ->assertJsonPath('data.restricted', false)
            ->assertJsonPath('data.restrictions', []);
    }

    public function test_an_overdue_balance_names_the_course_the_cause_and_what_to_pay(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse(overrides: ['title' => 'Web Development', 'currency' => 'GHS']);
        $this->makeEnrollment($student, $course, [
            'total_price' => 1200, 'amount_paid' => 350, 'balance_due' => 850, 'payment_deadline' => '2026-12-05 00:00:00',
        ]);

        $this->restrictions($student)
            ->assertJsonPath('data.restricted', true)
            ->assertJsonCount(1, 'data.restrictions')
            ->assertJsonPath('data.restrictions.0.course_id', (string) $course->id)
            ->assertJsonPath('data.restrictions.0.course_title', 'Web Development')
            ->assertJsonPath('data.restrictions.0.cause', 'overdue_balance')
            ->assertJsonPath('data.restrictions.0.can_pay_to_release', true)
            ->assertJsonPath('data.restrictions.0.currency', 'GHS')
            ->assertJsonPath('data.restrictions.0.balance_due', 850)
            ->assertJsonPath('data.restrictions.0.amount_paid', 350)
            ->assertJsonPath('data.restrictions.0.days_overdue', 10);

        // The same rule blocks the course content, with the matching code.
        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")
            ->assertForbidden()->assertJsonPath('code', 'OUTSTANDING_BALANCE');
    }

    public function test_an_administrators_hold_is_named_and_paying_does_not_release_it(): void
    {
        $student = $this->makeUser();
        $held = $this->makeCourse(overrides: ['title' => 'A held course']);
        $both = $this->makeCourse(overrides: ['title' => 'B held and overdue']);
        $this->makeEnrollment($student, $held, ['balance_due' => 0, 'access_locked' => true]);
        $this->makeEnrollment($student, $both, ['balance_due' => 100, 'payment_deadline' => '2026-12-01 00:00:00', 'access_locked' => true]);

        $this->restrictions($student)
            ->assertJsonCount(2, 'data.restrictions')
            ->assertJsonPath('data.restrictions.0.cause', 'admin_hold')
            ->assertJsonPath('data.restrictions.0.can_pay_to_release', false)
            ->assertJsonPath('data.restrictions.0.paused_since', null)
            ->assertJsonPath('data.restrictions.1.cause', 'admin_hold')
            ->assertJsonPath('data.restrictions.1.overdue', true)
            ->assertJsonPath('data.restrictions.1.can_pay_to_release', false);
    }

    private function pay($student, $course, float $amount, string $type = 'full'): void
    {
        $payment = $this->makePayment($student, $course, ['amount' => $amount, 'amount_minor' => (int) round($amount * 100), 'payment_type' => $type]);
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();
    }

    public function test_paying_the_overdue_balance_releases_it_straight_away(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();

        // A partial first payment after the course started leaves the rest overdue.
        $this->pay($student, $course, 20, 'enrollment_fee');
        $this->restrictions($student)
            ->assertJsonPath('data.restricted', true)
            ->assertJsonPath('data.restrictions.0.balance_due', 80);

        $this->pay($student, $course, 80);

        $this->restrictions($student)->assertJsonPath('data.restricted', false);
        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")->assertOk();
    }

    public function test_it_lists_only_the_students_own_current_enrolments(): void
    {
        $student = $this->makeUser();
        $overdue = ['balance_due' => 100, 'payment_deadline' => '2026-12-01 00:00:00'];
        $this->makeEnrollment($student, $this->makeCourse(), ['status' => 'withdrawn'] + $overdue);
        $this->makeEnrollment($this->makeUser(), $this->makeCourse(), $overdue);

        $this->restrictions($student)->assertJsonPath('data.restricted', false);
    }

    public function test_only_students_can_read_it(): void
    {
        foreach (['instructor', 'admin'] as $role) {
            $this->withBearer($this->makeUser($role))->getJson('/api/student/restrictions')->assertForbidden();
        }
        $this->asGuest()->getJson('/api/student/restrictions')->assertUnauthorized();
    }
}
