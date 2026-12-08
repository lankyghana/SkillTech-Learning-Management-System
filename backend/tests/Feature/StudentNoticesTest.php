<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\User;
use Tests\Feature\Admin\AdminTestCase;

/** What a student reads of the notices placed on their account (#62). */
class StudentNoticesTest extends AdminTestCase
{
    /** Places a notice the way an administrator does: create it, then publish it. */
    private function place(User $student, array $overrides = []): string
    {
        $id = $this->create($student, $overrides);
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertOk();

        return $id;
    }

    private function create(User $student, array $overrides = []): string
    {
        return (string) $this->asAdmin()->postJson('/api/admin/notices', array_merge([
            'title' => 'Bring your ID',
            'body' => "Please visit the office.\nBring a valid ID.",
            'category' => 'account',
            'audience' => 'student',
            'user_id' => $student->id,
        ], $overrides))->assertCreated()->json('data.id');
    }

    private function titles(User $student): array
    {
        return $this->withBearer($student)->getJson('/api/student/notices')->assertOk()->json('data.*.title');
    }

    public function test_a_placed_notice_is_on_the_students_next_load_with_its_full_text(): void
    {
        $student = $this->makeUser('student');
        $this->assertSame([], $this->titles($student));

        $id = $this->place($student);

        $notice = $this->withBearer($student)->getJson('/api/student/notices')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['id', 'title', 'body', 'category', 'published_at', 'expires_at'], array_keys($notice));
        $this->assertSame($id, $notice['id']);
        $this->assertSame("Please visit the office.\nBring a valid ID.", $notice['body']);
        $this->assertSame('account', $notice['category']);
        $this->assertNotNull($notice['published_at']);
    }

    public function test_unpublishing_or_archiving_a_notice_takes_it_off_the_list(): void
    {
        $student = $this->makeUser('student');
        $unpublished = $this->place($student, ['title' => 'To unpublish']);
        $archived = $this->place($student, ['title' => 'To archive']);
        $this->place($student, ['title' => 'Stays']);

        $this->asAdmin()->postJson("/api/admin/notices/{$unpublished}/unpublish", ['reason' => 'Sorted'])->assertOk();
        $this->asAdmin()->postJson("/api/admin/notices/{$archived}/archive", ['reason' => 'Sorted'])->assertOk();

        $this->assertSame(['Stays'], $this->titles($student));
    }

    public function test_only_notices_visible_now_are_listed_newest_first(): void
    {
        $student = $this->makeUser('student');
        $this->create($student, ['title' => 'Draft']);
        $this->place($student, ['title' => 'Older', 'expires_at' => now()->addDays(3)->toIso8601String()]);
        $this->travel(1)->hours();
        $this->place($student, ['title' => 'Newer']);
        $this->place($student, ['title' => 'Next week', 'publish_at' => now()->addWeek()->toIso8601String()]);

        $this->assertSame(['Newer', 'Older'], $this->titles($student));

        // The older one expires and the scheduled one starts.
        $this->travel(8)->days();
        $this->assertSame(['Next week', 'Newer'], $this->titles($student));
    }

    public function test_a_student_gets_only_notices_placed_on_their_own_account(): void
    {
        $student = $this->makeUser('student');
        $other = $this->makeUser('student');
        $this->place($student, ['title' => 'Mine']);
        $this->place($other, ['title' => 'Theirs']);
        $course = $this->priced();
        $this->enrolment($student, $course);
        $this->place($student, ['title' => 'For the course', 'audience' => Notice::AUDIENCE_COURSE, 'course_id' => (string) $course->id, 'user_id' => null]);
        $this->place($student, ['title' => 'For everyone', 'audience' => Notice::AUDIENCE_ALL_STUDENTS, 'user_id' => null]);

        $this->assertSame(['Mine'], $this->titles($student));
        $this->assertSame(['Theirs'], $this->titles($other));

        // Naming another account in the request changes nothing.
        $this->withBearer($student)->getJson("/api/student/notices?user_id={$other->id}&student_id={$other->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Mine');
        // The administrator's own view of a notice is closed to students.
        $theirs = Notice::query()->where('title', 'Theirs')->value('id');
        $this->withBearer($student)->getJson("/api/admin/notices/{$theirs}")->assertForbidden();
    }

    public function test_a_student_whose_course_is_paused_can_still_read_their_notices(): void
    {
        $student = $this->makeUser('student');
        $overdue = $this->priced();
        $held = $this->priced();
        $this->enrolment($student, $overdue, ['payment_deadline' => now()->subWeek()]);
        $this->enrolment($student, $held, ['access_locked' => true]);
        $this->place($student, ['title' => 'Why you are paused', 'category' => 'payment']);

        // Really restricted: neither course opens.
        $this->withBearer($student)->getJson("/api/courses/{$overdue->id}/sessions")->assertForbidden();
        $this->withBearer($student)->getJson("/api/courses/{$held->id}/sessions")->assertForbidden();

        $this->assertSame(['Why you are paused'], $this->titles($student));
    }

    public function test_a_deactivated_account_cannot_use_the_portal_at_all(): void
    {
        $student = $this->makeUser('student');
        $this->place($student);
        $student->forceFill(['status' => 'suspended'])->save();

        $this->withBearer($student)->getJson('/api/student/notices')->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
    }

    public function test_only_students_reach_the_endpoint(): void
    {
        $this->asGuest()->getJson('/api/student/notices')->assertUnauthorized();
        $this->withBearer($this->makeUser('instructor'))->getJson('/api/student/notices')->assertForbidden();
        $this->asAdmin()->getJson('/api/student/notices')->assertForbidden();
    }
}
