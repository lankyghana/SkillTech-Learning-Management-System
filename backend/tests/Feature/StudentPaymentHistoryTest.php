<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\InstallmentPlan;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\StudentInstallment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * A student's payment history (#50, PAY-12): every payment with its date, amount, status,
 * reference and the installment it settled, from the same split the administrators' per-student
 * history uses. Only the student's own, never an instructor, and still there while restricted.
 */
class StudentPaymentHistoryTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private string $enrollment;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-10 09:00:00');

        $this->course = $this->makeCourse(null, ['title' => 'Data Analysis', 'price' => 1000, 'start_date' => '2027-01-01']);
        $this->student = $this->makeUser();
        $this->enrollment = $this->makeEnrollment($this->student, $this->course, [
            'payment_status' => 'pending', 'total_price' => 1000, 'amount_paid' => 500, 'balance_due' => 500,
        ]);

        $plan = InstallmentPlan::query()->create([
            'course_id' => $this->course->id, 'name' => 'Two parts', 'currency' => 'GHS', 'total_minor' => 100000,
            'installment_count' => 2, 'grace_days' => 5, 'status' => InstallmentPlan::ACTIVE,
        ]);
        foreach ([[1, 40000, '2027-01-05'], [2, 60000, '2027-03-05']] as [$sequence, $amount, $due]) {
            StudentInstallment::query()->create([
                'enrollment_id' => $this->enrollment, 'plan_id' => $plan->id, 'plan_version' => 1, 'sequence' => $sequence,
                'amount_minor' => $amount, 'currency' => 'GHS', 'due_on' => $due, 'grace_ends_on' => Carbon::parse($due)->addDays(5),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pay(User $student, float $amount, string $status, string $reference, string $at): Payment
    {
        $payment = $this->makePayment($student, $this->course, [
            'amount' => $amount, 'amount_minor' => (int) round($amount * 100), 'status' => $status,
            'reference' => $reference, 'paystack_reference' => $reference,
            'verified_at' => $status === Payment::SUCCESSFUL ? $at : null,
        ]);
        DB::table('payments')->where('id', $payment->id)->update(['created_at' => $at]);

        return $payment;
    }

    private function history(User $as)
    {
        return $this->withBearer($as)->getJson('/api/student/payments');
    }

    public function test_a_student_sees_every_payment_with_all_listed_fields(): void
    {
        $first = $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-FIRST', '2027-01-03 10:00:00');
        $this->pay($this->student, 200, Payment::SUCCESSFUL, 'REF-SECOND', '2027-02-01 10:00:00');
        $this->pay($this->student, 100, Payment::FAILED, 'REF-FAILED', '2027-02-05 10:00:00');

        $rows = $this->history($this->student)->assertOk()->json();

        $this->assertSame(['REF-FAILED', 'REF-SECOND', 'REF-FIRST'], array_column($rows, 'reference'), 'newest first');

        $oldest = $rows[2];
        $this->assertSame((string) $first->id, $oldest['id']);
        $this->assertSame('Data Analysis', $oldest['course_title']);
        $this->assertSame(30000, $oldest['amount_minor']);
        $this->assertEquals(300, $oldest['amount']);
        $this->assertSame('GHS', $oldest['currency']);
        $this->assertSame('successful', $oldest['status']);
        $this->assertStringStartsWith('2027-01-03', $oldest['created_at']);
        $this->assertStringStartsWith('2027-01-03', $oldest['verified_at']);
        $this->assertSame([['sequence' => 1, 'due_on' => '2027-01-05', 'amount_minor' => 30000, 'currency' => 'GHS']], $oldest['installments']);

        // The second payment finishes installment 1 and starts installment 2.
        $this->assertSame([[1, 10000], [2, 10000]], array_map(fn ($part) => [$part['sequence'], $part['amount_minor']], $rows[1]['installments']));
        // A failed payment settles nothing.
        $this->assertSame([], $rows[0]['installments']);
        $this->assertNull($rows[0]['verified_at']);
    }

    public function test_the_split_matches_the_administrators_view_of_the_same_student(): void
    {
        $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-A', '2027-01-03 10:00:00');
        $this->pay($this->student, 200, Payment::SUCCESSFUL, 'REF-B', '2027-02-01 10:00:00');

        $student = collect($this->history($this->student)->json())->keyBy('id');
        $admin = collect($this->withBearer($this->makeUser('admin'))->getJson("/api/users/{$this->student->id}/payments")->assertOk()->json('data'))->keyBy('id');

        $this->assertEqualsCanonicalizing($admin->keys()->all(), $student->keys()->all());
        foreach ($student as $id => $row) {
            $this->assertSame(array_column($admin[$id]['installments'], 'amount_minor'), array_column($row['installments'], 'amount_minor'));
            $this->assertSame($admin[$id]['reference'], $row['reference']);
        }
    }

    public function test_a_refund_shows_on_the_payment(): void
    {
        $payment = $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-A', '2027-01-03 10:00:00');
        PaymentRefund::query()->create([
            'payment_id' => $payment->id, 'amount_minor' => 5000, 'currency' => 'GHS', 'reason' => 'Overcharged',
            'refunded_by' => $this->makeUser('admin')->id, 'refunded_at' => now(),
        ]);

        $row = $this->history($this->student)->json('0');

        $this->assertSame(5000, $row['refunded_minor']);
        $this->assertSame(25000, $row['installments'][0]['amount_minor']);
        $this->assertArrayNotHasKey('reason', $row);
    }

    public function test_a_student_never_receives_another_students_payments(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course);
        $theirs = $this->pay($other, 777, Payment::SUCCESSFUL, 'REF-THEIRS', '2027-01-04 10:00:00');
        $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-MINE', '2027-01-03 10:00:00');

        $rows = $this->history($this->student)->assertOk()->json();
        $this->assertSame(['REF-MINE'], array_column($rows, 'reference'));
        $this->assertNotContains((string) $theirs->id, array_column($rows, 'id'));

        // The only routes that take a student id are administrators' own.
        $this->withBearer($this->student)->getJson("/api/users/{$other->id}/payments")->assertForbidden();
        $this->withBearer($this->student)->getJson("/api/admin/payments?student_id={$other->id}")->assertForbidden();
        $this->withBearer($this->student)->getJson("/api/admin/payments/{$theirs->id}")->assertForbidden();
        // A student id in the query is ignored, not obeyed.
        $this->assertSame(['REF-MINE'], array_column($this->withBearer($this->student)->getJson("/api/student/payments?student_id={$other->id}")->json(), 'reference'));
    }

    public function test_an_instructor_is_denied_every_student_payment_history(): void
    {
        $instructor = $this->course->instructor()->first() ?? $this->makeUser('instructor');
        $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-A', '2027-01-03 10:00:00');

        $this->withBearer($instructor)->getJson('/api/student/payments')->assertForbidden();
        $this->withBearer($instructor)->getJson("/api/users/{$this->student->id}/payments")->assertForbidden();
        $this->withBearer($instructor)->getJson('/api/admin/payments')->assertForbidden();
    }

    public function test_a_restricted_student_can_still_view_their_history(): void
    {
        $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-A', '2027-01-03 10:00:00');
        DB::table('enrollments')->where('id', $this->enrollment)->update(['access_locked' => true, 'payment_deadline' => '2027-02-01 00:00:00']);

        $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")->assertForbidden();
        $this->history($this->student)->assertOk()->assertJsonPath('0.reference', 'REF-A');
    }

    public function test_provider_data_and_review_notes_never_reach_the_student(): void
    {
        $payment = $this->pay($this->student, 300, Payment::SUCCESSFUL, 'REF-A', '2027-01-03 10:00:00');
        DB::table('payments')->where('id', $payment->id)->update(['paystack_response' => json_encode(['authorization' => ['last4' => '4081']])]);
        DB::table('payment_reviews')->insert([
            'id' => (string) Str::uuid(), 'payment_id' => $payment->id, 'decision' => 'flagged',
            'note' => 'Internal note about this student', 'created_at' => now(),
        ]);

        $response = $this->history($this->student)->assertOk();

        $response->assertDontSee('4081')->assertDontSee('Internal note');
        $this->assertSame(
            ['id', 'course_id', 'course_title', 'amount', 'amount_minor', 'currency', 'status', 'payment_type', 'reference', 'created_at', 'verified_at', 'refunded_minor', 'installments'],
            array_keys($response->json('0')),
        );
    }
}
