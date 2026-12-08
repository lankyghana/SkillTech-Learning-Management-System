<?php

namespace Tests\Feature\Admin;

use App\Models\Announcement;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnnouncementManagementTest extends AdminTestCase
{
    private function body(array $overrides = []): array
    {
        return array_merge(['title' => 'Holiday', 'content' => 'The platform is closed on Friday.', 'audience' => 'platform'], $overrides);
    }

    private function make(array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/announcements', $this->body($overrides))->assertCreated()->json('data.id');
    }

    public function test_only_administrators_can_use_the_announcement_endpoints(): void
    {
        $id = $this->make();

        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/announcements')->assertStatus($expected);
            $client->getJson("/api/admin/announcements/{$id}")->assertStatus($expected);
            $client->postJson('/api/admin/announcements', $this->body())->assertStatus($expected);
            $client->putJson("/api/admin/announcements/{$id}", ['title' => 'Hijacked'])->assertStatus($expected);
            $client->postJson("/api/admin/announcements/{$id}/publish")->assertStatus($expected);
            $client->postJson("/api/admin/announcements/{$id}/unpublish")->assertStatus($expected);
            $client->postJson("/api/admin/announcements/{$id}/archive")->assertStatus($expected);
        }

        $this->assertSame('draft', DB::table('announcements')->where('id', $id)->value('status'));
    }

    public function test_an_announcement_is_created_as_a_draft_by_the_signed_in_administrator(): void
    {
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body())->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.phase', 'draft')
            ->assertJsonPath('data.author.id', $this->admin->id)->assertJsonPath('data.audience', 'platform');

        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'announcement.created')->where('actor_id', $this->admin->id)->count());
    }

    public function test_each_audience_and_its_course_requirement(): void
    {
        $course = $this->priced();

        foreach (['platform', 'students', 'instructors'] as $audience) {
            $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['audience' => $audience, 'course_id' => (string) $course->id]))
                ->assertCreated()->assertJsonPath('data.course', null);
        }
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['audience' => 'course']))->assertStatus(422)->assertJsonValidationErrors('course_id');
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['audience' => 'course', 'course_id' => (string) Str::uuid()]))->assertStatus(422)->assertJsonValidationErrors('course_id');
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['audience' => 'course', 'course_id' => (string) $course->id]))
            ->assertCreated()->assertJsonPath('data.course.id', (string) $course->id);
        // "student" is a notice audience, not an announcement one.
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['audience' => 'student']))->assertStatus(422);
    }

    public function test_validation_schedule_and_fields_the_client_cannot_set(): void
    {
        $this->asAdmin()->postJson('/api/admin/announcements', [])->assertStatus(422)->assertJsonValidationErrors(['title', 'content', 'audience']);
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['content' => str_repeat('a', 5001)]))->assertStatus(422);
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['expires_at' => now()->subDay()->toIso8601String()]))->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->asAdmin()->postJson('/api/admin/announcements', $this->body(['publish_at' => now()->addDays(4)->toIso8601String(), 'expires_at' => now()->addDays(2)->toIso8601String()]))
            ->assertStatus(422)->assertJsonValidationErrors('expires_at');

        foreach (['status' => 'published', 'published_at' => now()->toDateTimeString(), 'unpublished_at' => now()->toDateTimeString(), 'author_id' => 1] as $field => $value) {
            $this->asAdmin()->postJson('/api/admin/announcements', $this->body([$field => $value]))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, DB::table('announcements')->count());
    }

    public function test_lifecycle_scheduling_and_expiry(): void
    {
        $id = $this->make();
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/unpublish")->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/publish")->assertOk()->assertJsonPath('data.phase', 'live');
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/unpublish")->assertOk()->assertJsonPath('data.phase', 'unpublished');
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/publish")->assertOk();
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/archive")->assertOk()->assertJsonPath('data.phase', 'archived');
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/publish")->assertStatus(409);

        $scheduled = $this->make(['publish_at' => now()->addDays(2)->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/announcements/{$scheduled}/publish")->assertOk()->assertJsonPath('data.phase', 'scheduled');

        $lapsed = $this->make(['expires_at' => now()->addHour()->toIso8601String()]);
        DB::table('announcements')->where('id', $lapsed)->update(['expires_at' => now()->subMinute()]);
        $this->asAdmin()->postJson("/api/admin/announcements/{$lapsed}/publish")->assertStatus(422)->assertJsonPath('code', 'ALREADY_EXPIRED');

        $events = SecurityAuditLog::query()->where('target_id', $id)->orderBy('id')->pluck('event')->all();
        $this->assertSame(['announcement.created', 'announcement.published', 'announcement.unpublished', 'announcement.published', 'announcement.archived'], $events);
    }

    public function test_a_scheduled_announcement_can_be_corrected_until_it_goes_live(): void
    {
        $id = $this->make(['publish_at' => now()->addWeek()->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/publish")->assertOk()->assertJsonPath('data.phase', 'scheduled');

        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['content' => 'Corrected before anyone saw it.'])->assertOk();
        $this->assertSame('Corrected before anyone saw it.', DB::table('announcements')->where('id', $id)->value('content'));

        DB::table('announcements')->where('id', $id)->update(['publish_at' => now()->subHour()]);
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['publish_at' => now()->addWeek()->toIso8601String()])->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_PUBLISHED_IMMUTABLE');
    }

    public function test_what_can_be_edited_before_and_after_publication(): void
    {
        $id = $this->make();
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['title' => 'Holiday notice', 'content' => 'Closed on Friday and Monday.'])->assertOk()
            ->assertJsonPath('data.title', 'Holiday notice');

        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/publish")->assertOk();
        // The wording can be corrected (#40); the audience cannot.
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['content' => 'Corrected.'])->assertOk()->assertJsonPath('data.content', 'Corrected.');
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['audience' => 'students'])->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_PUBLISHED_IMMUTABLE');
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['expires_at' => now()->addWeek()->toIso8601String()])->assertOk();

        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/archive")->assertOk();
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['expires_at' => now()->addMonth()->toIso8601String()])->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_ARCHIVED');
        $this->asAdmin()->putJson('/api/admin/announcements/' . Str::uuid(), ['title' => 'Nope'])->assertNotFound();
    }

    public function test_listing_filters_search_and_pagination(): void
    {
        $course = $this->priced();
        $this->make(['title' => 'Alpha']);
        $live = $this->make(['title' => 'Bravo', 'audience' => 'students']);
        $this->asAdmin()->postJson("/api/admin/announcements/{$live}/publish")->assertOk();
        $this->make(['title' => 'Charlie', 'audience' => 'course', 'course_id' => (string) $course->id]);

        $count = fn (string $query) => $this->asAdmin()->getJson('/api/admin/announcements?' . $query)->assertOk()->json('total');

        $this->assertSame(3, $count(''));
        $this->assertSame(1, $count('status=published'));
        $this->assertSame(1, $count('phase=live'));
        $this->assertSame(2, $count('phase=draft'));
        $this->assertSame(1, $count('audience=students'));
        $this->assertSame(1, $count("course_id={$course->id}"));
        $this->assertSame(1, $count('search=Bravo'));
        $this->assertSame(3, $count('search=Friday'), 'Search reads the content as well as the title.');
        $this->asAdmin()->getJson('/api/admin/announcements?per_page=2&sort=title&direction=asc')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('last_page', 2);
        $this->asAdmin()->getJson('/api/admin/announcements?audience=student')->assertStatus(422);
        $this->asAdmin()->getJson('/api/admin/announcements?sort=content')->assertStatus(422);
        $this->asAdmin()->getJson("/api/admin/announcements/{$live}")->assertOk()->assertJsonPath('data.title', 'Bravo');
        $this->asAdmin()->getJson('/api/admin/announcements/' . Str::uuid())->assertNotFound();
    }

    public function test_there_is_no_way_to_delete_an_announcement(): void
    {
        $id = $this->make();

        $this->assertContains($this->asAdmin()->deleteJson("/api/admin/announcements/{$id}")->status(), [404, 405]);
        $this->assertSame(1, DB::table('announcements')->count());
    }

    public function test_a_row_written_with_only_the_original_columns_is_a_draft_course_announcement(): void
    {
        // Code deployed before the migration runs, or a script that still writes only the original columns,
        // gets the column defaults. (The migration's own backfill of existing rows to "published" is checked
        // separately, by running the migrations on a scratch database.)
        $course = $this->priced();
        $id = (string) Str::uuid();
        DB::table('announcements')->insert([
            'id' => $id, 'course_id' => (string) $course->id, 'title' => 'Old announcement', 'content' => 'Written before Phase 3',
            'author_id' => $this->admin->id, 'created_at' => now()->subYear(), 'updated_at' => now()->subYear(),
        ]);

        $row = Announcement::query()->findOrFail($id);

        // A row written by the old code has the column defaults, so it is a draft until an administrator publishes it.
        $this->assertSame('course', $row->audience);
        $this->assertSame('draft', $row->status);
        $this->asAdmin()->getJson("/api/admin/announcements/{$id}")->assertOk()->assertJsonPath('data.title', 'Old announcement');
    }
}
