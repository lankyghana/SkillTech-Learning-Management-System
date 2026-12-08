<?php

namespace Tests\Feature\Admin;

use App\Models\Cohort;
use App\Models\Notice;
use App\Models\Restriction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Finding accounts and reading one in full (#29). */
class UserDirectoryTest extends AdminTestCase
{
    /** The ids the list returns, sorted, so a test states which accounts and not their order. */
    private function found(array $query): array
    {
        $ids = $this->asAdmin()->getJson('/api/admin/users?' . http_build_query($query))->assertOk()->json('data.*.id');
        sort($ids);

        return $ids;
    }

    private function notice(User $student, array $overrides = []): Notice
    {
        return Notice::create(array_merge([
            'title' => 'Notice',
            'body' => 'Please read.',
            'category' => 'account',
            'audience' => Notice::AUDIENCE_STUDENT,
            'user_id' => $student->id,
            'status' => 'published',
            'published_at' => now()->subDay(),
            'created_by' => $this->admin->id,
        ], $overrides));
    }

    public function test_search_matches_part_of_a_name_full_name_or_email(): void
    {
        $byName = $this->makeUser('student', ['name' => 'Kwabena', 'email' => 'one@school.test']);
        $byFullName = $this->makeUser('student', ['name' => 'two', 'full_name' => 'Akosua Boateng', 'email' => 'two@school.test']);
        $byEmail = $this->makeUser('instructor', ['name' => 'three', 'email' => 'yaw.mensah@school.test']);

        $this->assertSame([$byName->id], $this->found(['search' => 'wabe']));
        $this->assertSame([$byFullName->id], $this->found(['search' => 'boat']));
        $this->assertSame([$byEmail->id], $this->found(['search' => 'w.mens']));
        // Capitals do not matter.
        $this->assertSame([$byFullName->id], $this->found(['search' => 'AKOSUA']));
        $this->assertSame([], $this->found(['search' => 'nobody']));
    }

    public function test_search_treats_wildcard_characters_as_text(): void
    {
        $underscored = $this->makeUser('student', ['email' => 'a_b@school.test']);
        $this->makeUser('student', ['email' => 'axb@school.test']);

        $this->assertSame([$underscored->id], $this->found(['search' => 'a_b']));
        $this->assertSame([], $this->found(['search' => '%']));
    }

    public function test_role_and_status_filter_alone_and_together(): void
    {
        $active = $this->makeUser('student', ['name' => 'Efua', 'status' => 'active']);
        $suspended = $this->makeUser('student', ['name' => 'Efua', 'status' => 'suspended']);
        $pending = $this->makeUser('student', ['name' => 'Kojo', 'status' => 'pending']);
        $instructor = $this->makeUser('instructor', ['name' => 'Efua', 'status' => 'suspended']);

        $this->assertSame([$active->id, $suspended->id, $pending->id], $this->found(['role' => 'student']));
        $this->assertSame([$suspended->id, $instructor->id], $this->found(['status' => 'suspended']));
        $this->assertSame([$suspended->id], $this->found(['role' => 'student', 'status' => 'suspended']));
        $this->assertSame([$suspended->id], $this->found(['role' => 'student', 'status' => 'suspended', 'search' => 'efu']));
        $this->assertSame([$pending->id], $this->found(['status' => 'pending']));
    }

    public function test_an_unknown_filter_value_is_refused(): void
    {
        $this->asAdmin()->getJson('/api/admin/users?role=owner')->assertStatus(422)->assertJsonValidationErrors('role');
        $this->asAdmin()->getJson('/api/admin/users?status=deleted')->assertStatus(422)->assertJsonValidationErrors('status');
        $this->asAdmin()->getJson('/api/admin/users?per_page=101')->assertStatus(422)->assertJsonValidationErrors('per_page');
    }

    public function test_the_list_is_paged_without_repeating_or_losing_accounts(): void
    {
        // All created in the same second, which is where an order on the date alone goes wrong.
        $this->freezeTime();
        foreach (range(1, 7) as $number) {
            $this->makeUser('student', ['name' => "Paged {$number}"]);
        }

        $first = $this->asAdmin()->getJson('/api/admin/users?search=Paged&per_page=3')->assertOk()
            ->assertJsonPath('total', 7)->assertJsonPath('last_page', 3)->assertJsonCount(3, 'data');
        $second = $this->asAdmin()->getJson('/api/admin/users?search=Paged&per_page=3&page=2')->assertJsonCount(3, 'data');
        $third = $this->asAdmin()->getJson('/api/admin/users?search=Paged&per_page=3&page=3')->assertJsonCount(1, 'data');

        $ids = array_merge($first->json('data.*.id'), $second->json('data.*.id'), $third->json('data.*.id'));
        $this->assertCount(7, array_unique($ids));
    }

    public function test_the_role_counts_ignore_the_filters(): void
    {
        $this->makeUser('student');
        $this->makeUser('student');
        $this->makeUser('instructor');

        $this->asAdmin()->getJson('/api/admin/users?role=instructor&search=zzz')->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('counts', ['all' => 4, 'student' => 2, 'instructor' => 1, 'admin' => 1]);
    }

    public function test_the_list_asks_the_database_the_same_number_of_times_however_many_accounts_there_are(): void
    {
        $queries = function (): int {
            $this->asAdmin();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/admin/users')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->makeUser('student');
        $few = $queries();

        foreach (range(1, 20) as $number) {
            $this->makeUser('student');
        }

        $this->assertSame($few, $queries());
    }

    public function test_neither_the_list_nor_the_detail_publishes_credentials(): void
    {
        $student = $this->makeUser('student');

        foreach (['/api/admin/users', "/api/admin/users/{$student->id}"] as $url) {
            $body = $this->asAdmin()->getJson($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('password', $body);
            $this->assertStringNotContainsString('remember_token', $body);
        }
    }

    public function test_the_detail_shows_the_profile_and_enrolments_with_cohort_and_payment_state(): void
    {
        $student = $this->makeUser('student', ['full_name' => 'Ama Owusu', 'phone' => '+233200000000', 'bio' => 'Evening classes.']);
        $cohort = Cohort::create(['code' => 'JAN-27', 'name' => 'January intake', 'starts_on' => '2027-01-11', 'status' => 'active']);
        $inCohort = $this->priced(['title' => 'Data Analysis']);
        $overdue = $this->priced(['title' => 'Web Design']);
        $this->enrolment($student, $inCohort, ['cohort_id' => (string) $cohort->id, 'enrolled_at' => now()]);
        $this->enrolment($student, $overdue, ['enrolled_at' => now()->subMonth(), 'payment_deadline' => now()->subWeek()]);

        $response = $this->asAdmin()->getJson("/api/admin/users/{$student->id}")->assertOk()
            ->assertJsonPath('data.full_name', 'Ama Owusu')
            ->assertJsonPath('data.role', 'student')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.phone', '+233200000000')
            ->assertJsonPath('data.bio', 'Evening classes.')
            ->assertJsonPath('data.is_protected', false)
            ->assertJsonCount(2, 'data.enrollments');

        $response->assertJsonPath('data.enrollments.0.course.title', 'Data Analysis')
            ->assertJsonPath('data.enrollments.0.cohort.code', 'JAN-27')
            ->assertJsonPath('data.enrollments.0.payment_status', 'pending')
            ->assertJsonPath('data.enrollments.0.balance_minor', 100000)
            ->assertJsonPath('data.enrollments.0.access.overdue', false)
            ->assertJsonPath('data.enrollments.1.course.title', 'Web Design')
            ->assertJsonPath('data.enrollments.1.cohort', null)
            ->assertJsonPath('data.enrollments.1.access.overdue', true);
    }

    public function test_the_detail_shows_only_the_live_notices_placed_on_this_account(): void
    {
        $student = $this->makeUser('student');
        $this->notice($student, ['title' => 'Live']);
        $this->notice($student, ['title' => 'Draft', 'status' => 'draft', 'published_at' => null]);
        $this->notice($student, ['title' => 'Archived', 'status' => 'archived']);
        $this->notice($student, ['title' => 'Expired', 'expires_at' => now()->subHour()]);
        $this->notice($student, ['title' => 'Scheduled', 'publish_at' => now()->addDay()]);
        $this->notice($this->makeUser('student'), ['title' => 'Someone else']);
        $this->notice($student, ['title' => 'Everyone', 'audience' => Notice::AUDIENCE_ALL_STUDENTS, 'user_id' => null]);

        $this->asAdmin()->getJson("/api/admin/users/{$student->id}")->assertOk()
            ->assertJsonCount(1, 'data.notices')
            ->assertJsonPath('data.notices.0.title', 'Live');
    }

    public function test_the_detail_shows_the_restrictions_still_in_force(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['title' => 'Cloud Basics']);
        $enrolment = $this->enrolment($student, $course, ['access_locked' => true]);

        $record = fn (array $attributes) => Restriction::create(array_merge([
            'user_id' => $student->id,
            'scope' => Restriction::SCOPE_ENROLLMENT,
            'enrollment_id' => $enrolment,
            'reason' => Restriction::REASON_MANUAL,
            'release_condition' => Restriction::RELEASE_ADMIN_ONLY,
            'restricted_at' => now(),
            'restricted_by' => $this->admin->id,
        ], $attributes));

        $record(['note' => 'Lifted earlier'])->release($this->admin, 'Settled');
        $record(['note' => 'Awaiting documents']);

        $this->asAdmin()->getJson("/api/admin/users/{$student->id}")->assertOk()
            ->assertJsonCount(1, 'data.restrictions')
            ->assertJsonPath('data.restrictions.0.note', 'Awaiting documents')
            ->assertJsonPath('data.restrictions.0.course.title', 'Cloud Basics')
            ->assertJsonPath('data.restrictions.0.restricted_by.id', $this->admin->id)
            ->assertJsonPath('data.enrollments.0.access.manually_restricted', true);
    }

    public function test_a_missing_account_is_not_found(): void
    {
        $this->asAdmin()->getJson('/api/admin/users/999999')->assertNotFound();
        $this->asAdmin()->getJson('/api/admin/users/abc')->assertNotFound();
        $this->asAdmin()->getJson("/api/admin/users/{$this->admin->id}abc")->assertNotFound();
    }

    public function test_only_administrators_reach_either_endpoint(): void
    {
        $student = $this->makeUser('student');
        $urls = ['/api/admin/users', "/api/admin/users/{$student->id}"];

        foreach ($urls as $url) {
            $this->asGuest()->getJson($url)->assertUnauthorized();
            // Not even for their own account.
            $this->withBearer($student)->getJson($url)->assertForbidden();
            $this->withBearer($this->makeUser('instructor'))->getJson($url)->assertForbidden();
        }
    }
}
