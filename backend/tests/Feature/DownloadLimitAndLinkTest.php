<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use App\Support\DownloadLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The download rate limit, and what a signed link allows after circumstances change.
 */
class DownloadLimitAndLinkTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private Course $course;

    private string $resourceId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->configurePaystack();
        $this->course = $this->makeCourse();
        Storage::disk('local')->put('uploads/handout.pdf', 'handout');
        $this->resourceId = (string) Str::uuid();
        DB::table('resources')->insert([
            'id' => $this->resourceId,
            'course_id' => (string) $this->course->id,
            'title' => 'Handout',
            'storage_path' => 'uploads/handout.pdf',
        ]);
    }

    private function student(): User
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->course);

        return $student;
    }

    private function link(User $user): string
    {
        return DownloadLinks::make('resources.download', ['resourceId' => $this->resourceId], $user);
    }

    private function limits(int $user, int $anonymous = 100, int $address = 1000): void
    {
        config(['downloads.per_minute' => compact('user', 'anonymous', 'address')]);
    }

    private function statusOf(string $url): int
    {
        return $this->asGuest()->getJson($url)->getStatusCode();
    }

    public function test_a_page_with_many_files_stays_within_the_limit(): void
    {
        $link = $this->link($this->student());

        // The general API limit of 60 does not apply to downloads.
        for ($i = 0; $i < 100; $i++) {
            $this->assertSame(200, $this->statusOf($link), "request {$i}");
        }
    }

    public function test_each_user_has_a_separate_allowance(): void
    {
        $this->limits(user: 3);
        $first = $this->link($this->student());
        $second = $this->link($this->student());

        foreach (range(1, 3) as $ignored) {
            $this->assertSame(200, $this->statusOf($first));
        }

        $this->asGuest()->getJson($first)->assertStatus(429)->assertHeader('Retry-After');
        $this->assertSame(200, $this->statusOf($second));

        $this->travel(61)->seconds();
        $this->assertSame(200, $this->statusOf($first));
    }

    public function test_a_forged_link_cannot_use_up_someone_elses_allowance(): void
    {
        $this->limits(user: 3, anonymous: 2);
        $student = $this->student();
        $forged = "/api/resources/{$this->resourceId}/download?expires=9999999999&user={$student->id}&signature=forged";

        $this->assertSame(403, $this->statusOf($forged));
        $this->assertSame(403, $this->statusOf($forged));
        $this->assertSame(429, $this->statusOf($forged));

        $this->assertSame(200, $this->statusOf($this->link($student)));
    }

    public function test_bearer_requests_are_counted_for_their_user(): void
    {
        $this->limits(user: 2);
        $student = $this->student();
        $url = "/api/resources/{$this->resourceId}/download";

        $this->withBearer($student)->get($url)->assertOk();
        $this->withBearer($student)->get($url)->assertOk();
        $this->withBearer($student)->getJson($url)->assertStatus(429);
        $this->withBearer($this->student())->get($url)->assertOk();
    }

    public function test_one_address_has_an_overall_ceiling(): void
    {
        $this->limits(user: 10, address: 3);

        foreach (range(1, 3) as $ignored) {
            $this->assertSame(200, $this->statusOf($this->link($this->student())));
        }

        $this->assertSame(429, $this->statusOf($this->link($this->student())));
    }

    public function test_the_general_api_limit_is_unchanged(): void
    {
        $user = $this->student();

        foreach (range(1, 60) as $ignored) {
            $this->withBearer($user)->getJson('/api/user')->assertOk();
        }

        $this->withBearer($user)->getJson('/api/user')->assertStatus(429);
        $this->assertSame(200, $this->statusOf($this->link($user)));
    }

    public function test_a_link_stops_working_when_access_is_removed(): void
    {
        $changes = [
            'enrollment removed' => fn (User $user) => DB::table('enrollments')->where('student_id', $user->id)->delete(),
            'balance overdue' => fn (User $user) => DB::table('enrollments')->where('student_id', $user->id)
                ->update(['balance_due' => 10, 'payment_deadline' => now()->subMinute()]),
            'account suspended' => fn (User $user) => DB::table('users')->where('id', $user->id)->update(['status' => 'suspended']),
        ];

        foreach ($changes as $name => $change) {
            $user = $this->student();
            $link = $this->link($user);
            $this->assertSame(200, $this->statusOf($link), $name);

            $change($user);

            $this->assertSame(403, $this->statusOf($link), $name);
        }
    }

    public function test_a_link_cannot_be_moved_to_another_user_or_file_or_extended(): void
    {
        $student = $this->student();
        $link = $this->link($student);

        $this->assertSame(403, $this->statusOf(str_replace("user={$student->id}", 'user=' . $this->student()->id, $link)));
        $this->assertSame(403, $this->statusOf(str_replace($this->resourceId, (string) Str::uuid(), $link)));
        $this->assertSame(403, $this->statusOf(preg_replace('/expires=\d+/', 'expires=9999999999', $link)));

        $this->travel(DownloadLinks::MINUTES)->minutes();
        $this->travel(1)->seconds();
        $this->assertSame(403, $this->statusOf($link));
    }

    /** Current policy: a link is not tied to a sign-in session. */
    public function test_a_link_works_for_its_lifetime_after_the_user_signs_out(): void
    {
        $student = $this->student();
        $link = $this->link($student);
        $this->withBearer($student)->postJson('/api/logout')->assertOk();

        $this->assertSame(200, $this->statusOf($link));
    }
}
