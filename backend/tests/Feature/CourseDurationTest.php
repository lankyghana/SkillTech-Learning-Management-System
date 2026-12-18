<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/** The length an administrator gives a course on its curriculum screen, in minutes to months. */
class CourseDurationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('admin');
        $this->course = $this->makeCourse();
    }

    private function save(?int $value, ?string $unit)
    {
        return $this->withBearer($this->admin)->postJson("/api/admin/courses/{$this->course->id}/curriculum", [
            'duration_value' => $value, 'duration_unit' => $unit, 'modules' => [['title' => 'Introduction']],
        ]);
    }

    public function test_a_curriculum_can_be_saved_with_no_modules_and_still_has_to_name_them(): void
    {
        $url = "/api/admin/courses/{$this->course->id}/curriculum";
        $this->save(4, 'weeks')->assertOk();
        $this->assertSame(1, $this->course->modules()->count());

        // An empty list is a real answer: the administrator removed every module.
        $this->withBearer($this->admin)->postJson($url, ['duration_value' => 4, 'duration_unit' => 'weeks', 'modules' => []])->assertOk();
        $this->assertSame(0, $this->course->modules()->count());
        $this->withBearer($this->admin)->getJson("/api/courses/{$this->course->id}/curriculum")->assertOk()->assertJsonPath('modules', []);

        // Leaving the field out is still refused, so a malformed request cannot wipe a curriculum.
        $this->save(4, 'weeks')->assertOk();
        $this->withBearer($this->admin)->postJson($url, ['duration_value' => 4, 'duration_unit' => 'weeks'])
            ->assertStatus(422)->assertJsonValidationErrors('modules');
        $this->assertSame(1, $this->course->modules()->count());
    }

    public function test_weeks_and_months_keep_the_week_count_they_always_set(): void
    {
        $this->save(3, 'months')->assertOk();
        $this->assertSame(12, (int) $this->course->fresh()->duration_weeks);

        $this->save(6, 'weeks')->assertOk();
        $this->assertSame(6, (int) $this->course->fresh()->duration_weeks);
    }

    /** @dataProvider shortUnits */
    public function test_hours_and_minutes_are_stored_as_given_and_leave_no_week_count(string $unit): void
    {
        $this->save(8, 'weeks')->assertOk();

        $this->save(40, $unit)->assertOk();

        $course = $this->course->fresh();
        $this->assertSame(40, (int) $course->duration_value);
        $this->assertSame($unit, $course->duration_unit);
        // Changing from weeks must not leave the old 8 weeks behind.
        $this->assertSame(0, (int) $course->duration_weeks);
        $this->withBearer($this->admin)->getJson("/api/courses/{$this->course->id}/curriculum")
            ->assertOk()->assertJsonPath('duration_unit', $unit)->assertJsonPath('duration_value', 40);
    }

    public static function shortUnits(): array
    {
        return ['hours' => ['hours'], 'minutes' => ['minutes']];
    }

    public function test_any_other_unit_is_refused_and_nothing_changes(): void
    {
        $this->save(2, 'weeks')->assertOk();

        $this->save(5, 'days')->assertStatus(422)->assertJsonValidationErrors('duration_unit');

        $this->assertSame('weeks', $this->course->fresh()->duration_unit);
    }
}
