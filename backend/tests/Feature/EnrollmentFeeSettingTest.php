<?php

namespace Tests\Feature;

use App\Models\EnrollmentIntent;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * PUT /api/platform-settings/enrollment-fee: the platform-wide fee set by administrators.
 *
 * JSON has one number type and a whole amount is sent without a fraction (60, not 60.0).
 * assertJsonPath compares strictly, so whole amounts are expected as integers.
 */
class EnrollmentFeeSettingTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const URL = '/api/platform-settings/enrollment-fee';

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
        $this->withoutMiddleware(ThrottleRequests::class);
        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '20');
    }

    public function test_an_administrator_changes_the_fee_and_the_new_value_is_returned(): void
    {
        $this->withBearer($this->makeUser('admin'))
            ->putJson(self::URL, ['enrollment_fee' => 45.5])
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 45.5)
            ->assertJsonPath('currency', 'GHS');

        $this->assertSame('45.5', Setting::getValue('enrollment_fee'));
    }

    public function test_the_fee_can_be_set_to_zero(): void
    {
        $this->withBearer($this->makeUser('admin'))
            ->putJson(self::URL, ['enrollment_fee' => 0])
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 0);
    }

    public function test_the_public_settings_show_the_current_fee_without_sign_in(): void
    {
        $this->asGuest()->getJson('/api/platform-settings')
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 20);

        $this->withBearer($this->makeUser('admin'))->putJson(self::URL, ['enrollment_fee' => 35])->assertOk();

        $this->asGuest()->getJson('/api/platform-settings')
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 35);
    }

    public function test_the_new_fee_is_used_by_the_enrollment_quote(): void
    {
        $this->withBearer($this->makeUser('admin'))->putJson(self::URL, ['enrollment_fee' => 60])->assertOk();

        $intent = EnrollmentIntent::create([
            'user_id' => $this->makeUser('student', ['has_active_enrollment' => false])->id,
            'state' => 'pending',
        ]);
        $course = $this->makeCourse(null, ['price' => 300]);

        $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ])
            ->assertOk()
            ->assertJsonPath('enrollment_fee', 60)
            ->assertJsonPath('balance_due', 240);
    }

    public function test_students_and_instructors_cannot_change_the_fee(): void
    {
        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))
                ->putJson(self::URL, ['enrollment_fee' => 1])
                ->assertForbidden();
        }

        $this->assertSame('20', Setting::getValue('enrollment_fee'));
    }

    public function test_a_guest_cannot_change_the_fee(): void
    {
        $this->asGuest()->putJson(self::URL, ['enrollment_fee' => 1])->assertUnauthorized();

        $this->assertSame('20', Setting::getValue('enrollment_fee'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidFees(): array
    {
        return [
            'missing' => [[]],
            'negative' => [['enrollment_fee' => -1]],
            'not a number' => [['enrollment_fee' => 'free']],
            'empty' => [['enrollment_fee' => '']],
            'a list' => [['enrollment_fee' => [10]]],
        ];
    }

    /**
     * @dataProvider invalidFees
     */
    public function test_an_invalid_fee_is_refused_and_nothing_changes(array $body): void
    {
        $this->withBearer($this->makeUser('admin'))
            ->putJson(self::URL, $body)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['enrollment_fee']);

        $this->assertSame('20', Setting::getValue('enrollment_fee'));
    }
}
