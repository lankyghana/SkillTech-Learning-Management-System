<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Instructors announce to the students of one course they teach (#75).
 */
class InstructorAnnouncementTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $enrolled;

    private User $bystander;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);
        $this->enrolled = $this->makeUser();
        $this->makeEnrollment($this->enrolled, $this->course, ['status' => 'active']);
        // Enrolled in a different course only.
        $this->bystander = $this->makeUser();
        $this->makeEnrollment($this->bystander, $this->makeCourse($this->makeUser('instructor')), ['status' => 'active']);
    }

    private function write(array $fields = [], ?User $as = null, ?Course $course = null)
    {
        return $this->withBearer($as ?? $this->instructor)->postJson('/api/courses/' . ($course ?? $this->course)->id . '/announcements', $fields + [
            'title' => 'Class moved', 'content' => 'Tomorrow we meet in room 4.',
        ]);
    }

    private function publish(string $id, ?User $as = null)
    {
        return $this->withBearer($as ?? $this->instructor)->postJson("/api/announcements/{$id}/publish");
    }

    private function seenBy(User $student): array
    {
        return collect($this->withBearer($student)->getJson('/api/student/announcements')->assertOk()->json('data'))->pluck('title')->all();
    }

    private function told(User $user): int
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->where('type', 'announcement.published')->count();
    }

    public function test_an_announcement_reaches_exactly_the_enrolled_students_of_the_chosen_course(): void
    {
        $withdrawn = $this->makeUser();
        $this->makeEnrollment($withdrawn, $this->course, ['status' => 'withdrawn']);
        $assistant = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $assistant->id, 'starts_on' => now()->subDay()->toDateString()]);
        $outsider = $this->makeUser('instructor');

        $id = $this->write()->assertCreated()->assertJsonPath('data.audience', 'course')->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->assertSame([], $this->seenBy($this->enrolled), 'a draft is not shown');

        $this->publish($id)->assertOk()->assertJsonPath('data.phase', 'live');

        $this->assertSame(['Class moved'], $this->seenBy($this->enrolled));
        $this->assertSame([], $this->seenBy($this->bystander));
        $this->assertSame([], $this->seenBy($withdrawn));
        $this->assertSame(1, $this->told($this->enrolled));
        $this->assertSame(1, $this->told($assistant), 'the course\'s other instructors are told');
        foreach ([$this->bystander, $withdrawn, $outsider, $this->instructor] as $nobody) {
            $this->assertSame(0, $this->told($nobody), 'the writer and everyone outside the class are not told');
        }
    }

    public function test_an_instructor_cannot_announce_to_a_course_they_do_not_teach(): void
    {
        $outsider = $this->makeUser('instructor');
        $other = $this->makeCourse($outsider);
        $ended = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $ended->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subDay()->toDateString()]);

        $this->write(as: $outsider)->assertForbidden();
        $this->write(as: $ended)->assertForbidden();
        $this->write(as: $this->makeUser('student'))->assertForbidden();
        $this->withBearer($outsider)->getJson("/api/courses/{$this->course->id}/announcements")->assertForbidden();
        $this->assertDatabaseCount('announcements', 0);

        $this->write(as: $outsider, course: $other)->assertCreated();
    }

    public function test_who_it_reaches_cannot_be_chosen_by_the_writer(): void
    {
        foreach ([['audience' => 'platform'], ['audience' => 'students'], ['audience' => 'cohort'], ['course_id' => (string) $this->makeCourse()->id], ['cohort_id' => (string) Str::uuid()], ['status' => 'published'], ['author_id' => 1]] as $extra) {
            $this->write($extra)->assertUnprocessable();
        }
        $this->assertDatabaseCount('announcements', 0);

        $id = $this->write()->assertCreated()->json('data.id');
        foreach ([['audience' => 'platform'], ['course_id' => (string) $this->makeCourse()->id]] as $extra) {
            $this->withBearer($this->instructor)->putJson("/api/announcements/{$id}", $extra)->assertUnprocessable();
        }
        $this->assertSame('course', Announcement::query()->findOrFail($id)->audience);
        $this->assertSame((string) $this->course->id, (string) Announcement::query()->findOrFail($id)->course_id);
    }

    public function test_editing_and_withdrawing_update_what_students_see(): void
    {
        $id = $this->write()->json('data.id');
        $this->publish($id)->assertOk();

        $this->withBearer($this->instructor)->putJson("/api/announcements/{$id}", ['content' => 'Correction: room 5.'])->assertOk();
        $shown = collect($this->withBearer($this->enrolled)->getJson('/api/student/announcements')->json('data'))->firstWhere('id', $id);
        $this->assertSame('Correction: room 5.', $shown['content']);
        $this->assertSame('Correction: room 5.', DB::table('notifications')->where('notifiable_id', $this->enrolled->id)->value('data') ? json_decode(DB::table('notifications')->where('notifiable_id', $this->enrolled->id)->value('data'), true)['body'] : null);

        $this->withBearer($this->instructor)->postJson("/api/announcements/{$id}/unpublish", ['reason' => 'Sent too early'])->assertOk()->assertJsonPath('data.status', 'unpublished');
        $this->assertSame([], $this->seenBy($this->enrolled));
        $this->assertSame(0, $this->told($this->enrolled), 'the notification is taken back');

        $this->publish($id)->assertOk();
        $this->assertSame(['Class moved'], $this->seenBy($this->enrolled));
        $this->withBearer($this->instructor)->postJson("/api/announcements/{$id}/archive")->assertOk();
        $this->assertSame([], $this->seenBy($this->enrolled));
        $this->withBearer($this->instructor)->putJson("/api/announcements/{$id}", ['title' => 'Too late'])->assertStatus(409);
    }

    public function test_an_instructor_manages_only_their_own_announcements(): void
    {
        $assistant = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $assistant->id, 'starts_on' => now()->subDay()->toDateString()]);
        $mine = $this->write()->json('data.id');
        $theirs = $this->write(['title' => 'From the assistant'], $assistant)->json('data.id');

        $this->assertSame(['Class moved'], collect($this->withBearer($this->instructor)->getJson("/api/courses/{$this->course->id}/announcements")->json('data'))->pluck('title')->all());

        foreach (['publish', 'unpublish', 'archive'] as $action) {
            $this->withBearer($this->instructor)->postJson("/api/announcements/{$theirs}/{$action}")->assertNotFound();
        }
        $this->withBearer($this->instructor)->putJson("/api/announcements/{$theirs}", ['title' => 'Hijacked'])->assertNotFound();
        $this->assertSame('From the assistant', Announcement::query()->findOrFail($theirs)->title);

        // An administrator's announcement to the same course is not theirs either.
        $admin = $this->makeUser('admin');
        $adminOwn = $this->withBearer($admin)->postJson('/api/admin/announcements', ['title' => 'From admin', 'content' => 'Hi', 'audience' => 'course', 'course_id' => (string) $this->course->id])->assertCreated()->json('data.id');
        $this->withBearer($this->instructor)->putJson("/api/announcements/{$adminOwn}", ['title' => 'Hijacked'])->assertNotFound();
        $this->assertNotNull($mine);
    }

    public function test_once_the_assignment_ends_the_instructor_can_no_longer_change_what_they_wrote(): void
    {
        $id = $this->write()->json('data.id');
        $this->publish($id)->assertOk();

        CourseInstructor::query()->where('instructor_id', $this->instructor->id)->update(['ends_on' => now()->subDay()->toDateString()]);

        foreach (['publish', 'unpublish', 'archive'] as $action) {
            $this->withBearer($this->instructor)->postJson("/api/announcements/{$id}/{$action}")->assertForbidden();
        }
        $this->withBearer($this->instructor)->putJson("/api/announcements/{$id}", ['title' => 'Still mine?'])->assertForbidden();
        $this->assertSame('published', Announcement::query()->findOrFail($id)->status);
    }

    public function test_a_scheduled_announcement_waits_for_its_time_and_validates_its_dates(): void
    {
        $this->write(['expires_at' => now()->subDay()->toIso8601String()])->assertUnprocessable();
        $this->write(['publish_at' => now()->addDays(2)->toIso8601String(), 'expires_at' => now()->addDay()->toIso8601String()])->assertUnprocessable();

        $id = $this->write(['publish_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data.id');
        $this->publish($id)->assertOk()->assertJsonPath('data.phase', 'scheduled');
        $this->assertSame([], $this->seenBy($this->enrolled));
        $this->assertSame(0, $this->told($this->enrolled));
    }

    public function test_every_change_is_recorded_and_the_text_is_validated(): void
    {
        $this->write(['title' => 'x'])->assertUnprocessable();
        $this->write(['content' => ''])->assertUnprocessable();
        $this->write(['content' => str_repeat('a', 5001)])->assertUnprocessable();

        $id = $this->write()->json('data.id');
        $this->publish($id)->assertOk();
        $this->withBearer($this->instructor)->postJson("/api/announcements/{$id}/unpublish")->assertOk();

        foreach (['announcement.created', 'announcement.published', 'announcement.unpublished'] as $event) {
            $this->assertSame(1, SecurityAuditLog::query()->where('event', $event)->count(), $event);
        }
    }
}
