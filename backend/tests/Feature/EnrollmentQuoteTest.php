<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * POST /api/enrollment/quote: what a prospective student is shown before paying.
 *
 * JSON has one number type and a whole amount is sent without a fraction (500, not 500.0).
 * assertJsonPath compares strictly, so whole amounts are expected as integers.
 */
class EnrollmentQuoteTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '20');
    }

    private function intent(): EnrollmentIntent
    {
        return EnrollmentIntent::create([
            'user_id' => $this->makeUser('student', ['has_active_enrollment' => false])->id,
            'state' => 'pending',
        ]);
    }

    private function quote(EnrollmentIntent $intent, Course $course)
    {
        return $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ]);
    }

    public function test_the_quote_splits_the_price_into_the_fee_and_the_balance(): void
    {
        $intent = $this->intent();
        $course = $this->makeCourse(null, ['price' => 500]);

        $this->quote($intent, $course)
            ->assertOk()
            ->assertJsonPath('enrollment_intent_id', (string) $intent->id)
            ->assertJsonPath('course_id', (string) $course->id)
            ->assertJsonPath('currency', 'GHS')
            ->assertJsonPath('total_price', 500)
            ->assertJsonPath('enrollment_fee', 20)
            ->assertJsonPath('balance_due', 480);
    }

    public function test_the_quote_needs_no_sign_in(): void
    {
        $this->quote($this->intent(), $this->makeCourse())->assertOk();
    }

    public function test_the_fee_is_zero_when_none_is_configured(): void
    {
        Setting::query()->where('key', 'enrollment_fee')->delete();
        Setting::setValue('platform_currency', 'GHS');

        $this->quote($this->intent(), $this->makeCourse(null, ['price' => 300]))
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 0)
            ->assertJsonPath('balance_due', 300);
    }

    public function test_the_fee_never_exceeds_the_course_price(): void
    {
        Setting::setValue('enrollment_fee', '1000');

        $this->quote($this->intent(), $this->makeCourse(null, ['price' => 150]))
            ->assertOk()
            ->assertJsonPath('total_price', 150)
            ->assertJsonPath('enrollment_fee', 150)
            ->assertJsonPath('balance_due', 0);
    }

    public function test_a_negative_stored_fee_is_treated_as_zero(): void
    {
        Setting::setValue('enrollment_fee', '-50');

        $this->quote($this->intent(), $this->makeCourse(null, ['price' => 200]))
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 0)
            ->assertJsonPath('balance_due', 200);
    }

    public function test_a_changed_fee_applies_to_the_next_quote(): void
    {
        $intent = $this->intent();
        $course = $this->makeCourse(null, ['price' => 400]);

        $this->quote($intent, $course)->assertJsonPath('enrollment_fee', 20);

        Setting::setValue('enrollment_fee', '75');

        $this->quote($intent, $course)
            ->assertJsonPath('enrollment_fee', 75)
            ->assertJsonPath('balance_due', 325);
    }

    public function test_the_course_currency_is_used_and_the_platform_currency_is_the_fallback(): void
    {
        $intent = $this->intent();

        $this->quote($intent, $this->makeCourse(null, ['currency' => 'USD']))
            ->assertOk()
            ->assertJsonPath('currency', 'USD');

        $this->quote($intent, $this->makeCourse(null, ['currency' => null]))
            ->assertOk()
            ->assertJsonPath('currency', 'GHS');
    }

    public function test_the_start_date_of_the_course_is_included(): void
    {
        $course = $this->makeCourse(null, ['start_date' => now()->addWeek()]);

        $response = $this->quote($this->intent(), $course)->assertOk();

        $this->assertNotNull($response->json('start_date'));
        $this->assertSame($course->fresh()->start_date->getTimestamp(), strtotime((string) $response->json('start_date')));
    }

    public function test_the_quote_is_refused_without_both_identifiers(): void
    {
        $this->asGuest()->postJson('/api/enrollment/quote', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['enrollment_intent_id', 'course_id']);
    }

    public function test_the_quote_is_refused_for_identifiers_that_are_not_uuids(): void
    {
        $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => '1',
            'course_id' => 'not-a-uuid',
        ])->assertStatus(422)->assertJsonValidationErrors(['enrollment_intent_id', 'course_id']);
    }

    public function test_the_quote_is_refused_for_an_unknown_intent_or_course(): void
    {
        $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => (string) Str::uuid(),
            'course_id' => (string) $this->makeCourse()->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['enrollment_intent_id']);

        $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => (string) $this->intent()->id,
            'course_id' => (string) Str::uuid(),
        ])->assertStatus(422)->assertJsonValidationErrors(['course_id']);
    }
}
