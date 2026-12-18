<?php

namespace Tests\Concurrency;

/**
 * Starting payments with the same discount code at the same moment on MySQL. Every request goes
 * through the real routes; only the payment provider is faked. The code's row is locked while its
 * uses are counted, so a code with one use left is given to exactly one payment.
 */
class DiscountCodeConcurrencyTest extends ConcurrencyTestCase
{
    private const NEW_STUDENT = ['student' => ['status' => 'pending', 'has_active_enrollment' => false], 'intent' => true];

    /** @param array<string, mixed> $seed */
    private function start(array $seed, string $code): array
    {
        return ['action' => 'initiate', 'args' => ['body' => [
            'course_id' => $seed['course_id'], 'enrollment_intent_id' => $seed['intent_id'], 'payment_type' => 'full', 'discount_code' => $code,
        ]]];
    }

    /** One course, and one new student with an intent for each request. */
    private function students(int $count): array
    {
        $first = $this->one('seed', self::NEW_STUDENT);
        $seeds = [$first];
        for ($i = 1; $i < $count; $i++) {
            $seeds[] = $this->one('seed', self::NEW_STUDENT + ['course_id' => $first['course_id']]);
        }

        return $seeds;
    }

    public function test_a_code_with_one_use_left_goes_to_exactly_one_of_many_students(): void
    {
        for ($round = 1; $round <= 3; $round++) {
            $this->one('reset');
            $seeds = $this->students(6);
            $codeId = $this->one('create_code', ['code' => 'LASTONE', 'max_uses' => 1])['code_id'];

            $results = $this->together(array_map(fn (array $seed) => $this->start($seed, 'LASTONE'), $seeds));

            $statuses = array_column($results, 'status');
            $this->assertSame(1, count(array_filter($statuses, fn ($status) => $status === 200)), "Round {$round}: " . json_encode($statuses));
            foreach ($results as $result) {
                if ($result['status'] !== 200) {
                    $this->assertSame(422, $result['status']);
                    $this->assertSame('DISCOUNT_EXHAUSTED', $result['body']['code']);
                }
                $this->assertSame([], $result['errors']);
            }

            $state = $this->one('inspect_code', ['code_id' => $codeId, 'course_id' => $seeds[0]['course_id']]);
            $this->assertCount(1, $state['redemptions'], 'One use is held.');
            $this->assertSame('reserved', $state['redemptions'][0]['status']);
            $this->assertSame(1, $state['payments'], 'Only the winner has a payment.');
        }
    }

    public function test_a_code_with_three_uses_left_is_given_three_times_and_no_more(): void
    {
        $seeds = $this->students(8);
        $codeId = $this->one('create_code', ['code' => 'THREE', 'max_uses' => 3])['code_id'];
        $before = $this->one('inspect_code', ['code_id' => $codeId, 'course_id' => $seeds[0]['course_id']])['deadlocks'];

        $results = $this->together(array_map(fn (array $seed) => $this->start($seed, 'THREE'), $seeds));

        $this->assertSame(3, count(array_filter(array_column($results, 'status'), fn ($status) => $status === 200)));
        $state = $this->one('inspect_code', ['code_id' => $codeId, 'course_id' => $seeds[0]['course_id']]);
        $this->assertCount(3, $state['redemptions']);
        $this->assertSame(3, $state['payments']);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_one_student_starting_twice_at_once_holds_the_code_once(): void
    {
        $seed = $this->one('seed', self::NEW_STUDENT);
        $codeId = $this->one('create_code', ['code' => 'ONCE'])['code_id'];

        $results = $this->together([$this->start($seed, 'ONCE'), $this->start($seed, 'ONCE')]);

        $this->assertSame([], array_merge(...array_column($results, 'errors')));
        $state = $this->one('inspect_code', ['code_id' => $codeId, 'course_id' => $seed['course_id']]);
        $held = array_filter($state['redemptions'], fn (array $row) => $row['status'] === 'reserved');
        $this->assertCount(1, $held, 'A student holds a code once, however many payments they start.');
    }
}
