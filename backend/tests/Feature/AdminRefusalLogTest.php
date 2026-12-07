<?php

namespace Tests\Feature;

use App\Models\SecurityAuditLog;
use App\Support\AdminRefusals;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/** Every refused administrative request is recorded, once, without the request's data (#41). */
class AdminRefusalLogTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // One test sends more requests than a rate limit window allows.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function refusals()
    {
        return SecurityAuditLog::query()->where('event', AdminRefusals::EVENT)->orderBy('id')->get();
    }

    /** @return array<string, array<int, string>> */
    private function adminRoutes(): array
    {
        return array_filter(config('rbac.route_permissions'), fn (array $needed) => in_array('admin.manage', $needed, true));
    }

    private function address(string $route): array
    {
        [$method, $uri] = explode(' ', $route);

        return [$method, '/' . preg_replace('/\{[^}]+\}/', (string) Str::uuid(), $uri)];
    }

    public function test_every_administrative_route_records_exactly_one_entry_for_each_refused_role(): void
    {
        foreach (['student', 'instructor'] as $role) {
            $user = $this->makeUser($role);

            foreach (array_keys($this->adminRoutes()) as $route) {
                [$method, $uri] = $this->address($route);
                $before = SecurityAuditLog::query()->count();

                $this->withBearer($user)->json($method, $uri)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

                $this->assertSame($before + 1, SecurityAuditLog::query()->count(), "{$role} on [{$route}]");
                $entry = SecurityAuditLog::query()->latest('id')->first();
                $this->assertSame(
                    [AdminRefusals::EVENT, $user->id, $role, AdminRefusals::MISSING_PERMISSION, $method, explode(' ', $route)[1], ltrim($uri, '/')],
                    [$entry->event, $entry->actor_id, $entry->context['actor_role'], $entry->context['reason'], $entry->context['method'], $entry->context['route'], $entry->context['path']],
                    "{$role} on [{$route}]",
                );
                $this->assertNotNull($entry->created_at);
                $this->assertNotEmpty($entry->context['action']);
            }
        }
    }

    public function test_an_account_refused_before_the_permission_check_is_recorded_too(): void
    {
        $pending = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $suspended = $this->makeUser('admin', ['status' => 'suspended']);

        $this->withBearer($pending)->getJson('/api/admin/metrics')->assertForbidden()->assertJsonPath('next_step', 'select-course');
        $this->withBearer($suspended)->getJson('/api/admin/metrics')->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->assertSame(
            [[$pending->id, AdminRefusals::ENROLLMENT_INCOMPLETE], [$suspended->id, AdminRefusals::ACCOUNT_RESTRICTED]],
            $this->refusals()->map(fn ($entry) => [$entry->actor_id, $entry->context['reason']])->all(),
        );
    }

    public function test_an_instructor_changing_an_administrator_only_field_is_recorded(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);

        $this->withBearer($instructor)->putJson("/api/courses/{$course->id}", ['price' => 1])
            ->assertForbidden()->assertJsonPath('code', 'ADMIN_ONLY_FIELDS');

        $entry = $this->refusals()->sole();
        $this->assertSame([$instructor->id, AdminRefusals::ADMIN_ONLY_FIELDS, ['price']], [$entry->actor_id, $entry->context['reason'], $entry->context['fields']]);
        $this->assertEquals(100, $course->fresh()->price);
    }

    public function test_a_signed_out_attempt_is_recorded_without_inventing_an_identity_and_only_so_often(): void
    {
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $this->asGuest()->getJson('/api/users')->assertUnauthorized();
        }

        $entries = $this->refusals();
        $this->assertCount(10, $entries);
        $first = $entries->first();
        $this->assertSame([null, null, null, '127.0.0.1'], [$first->actor_id, $first->actor_email, $first->subject_id, $first->ip_address]);
        $this->assertSame(AdminRefusals::UNAUTHENTICATED, $first->context['reason']);
        $this->assertArrayNotHasKey('actor_role', $first->context);
    }

    /**
     * Signed-in refusals have no cap of their own. What bounds them is the API's limit per user,
     * which is applied before the permission check: 60 entries a minute for each account at most.
     */
    public function test_one_signed_in_account_cannot_add_entries_faster_than_the_api_limit(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $token = $this->makeUser()->createToken('auth_token')->plainTextToken;
        $statuses = [];

        for ($attempt = 0; $attempt < 75; $attempt++) {
            $statuses[] = $this->asGuest()->withToken($token)->getJson('/api/users')->getStatusCode();
        }

        $this->assertSame([403 => 60, 429 => 15], array_count_values($statuses));
        $this->assertCount(60, $this->refusals());
    }

    public function test_nothing_outside_the_administrative_routes_is_recorded(): void
    {
        $student = $this->makeUser();
        $admin = $this->makeUser('admin');

        $this->asGuest()->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->getJson('/api/student/dashboard')->assertUnauthorized();
        $this->asGuest()->postJson('/api/payments/verify', ['reference' => 'unknown'])->assertForbidden();
        $this->withBearer($admin)->getJson('/api/student/dashboard')->assertForbidden();
        $this->withBearer($student)->getJson('/api/assignments')->assertForbidden();
        // An allowed administrator, with invalid input and a missing record: not refusals of permission.
        $this->withBearer($admin)->postJson('/api/users', [])->assertStatus(422);
        $this->withBearer($admin)->getJson('/api/users/999999')->assertNotFound();

        $this->assertCount(0, $this->refusals());
    }

    public function test_no_request_data_or_credential_reaches_the_entry(): void
    {
        $student = $this->makeUser();

        $this->withBearer($student)
            ->withHeader('X-Request-ID', 'req-42')
            ->postJson('/api/users?token=query-secret', [
                'name' => 'Private Person', 'email' => 'private@example.com', 'password' => 'Body-Secret-1', 'paystack_secret_key' => 'sk_live_abc123',
            ])->assertForbidden();
        $this->withBearer($student)
            ->withHeader('X-Request-ID', 'not a valid id: Bearer abc')
            ->getJson('/api/users/sk_live_pathsecret123')->assertForbidden();

        [$first, $second] = $this->refusals()->all();
        $stored = json_encode([$first->getAttributes(), $second->getAttributes()]);
        foreach (['query-secret', 'Body-Secret-1', 'sk_live_abc123', 'private@example.com', 'Private Person', 'sk_live_pathsecret123', 'Bearer'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertSame('req-42', $first->context['request_id']);
        $this->assertArrayNotHasKey('request_id', $second->context);
    }

    public function test_a_failure_to_record_does_not_change_the_answer(): void
    {
        $student = $this->makeUser();
        Exceptions::fake();
        Schema::rename('security_audit_logs', 'security_audit_logs_unavailable');

        try {
            $this->withBearer($student)->getJson('/api/users')->assertForbidden()->assertExactJson(['code' => 'FORBIDDEN', 'message' => 'Forbidden.']);
            $this->asGuest()->getJson('/api/users')->assertUnauthorized();
        } finally {
            Schema::rename('security_audit_logs_unavailable', 'security_audit_logs');
        }

        Exceptions::assertReported(QueryException::class);
    }

    public function test_only_administrators_can_read_the_entries_and_they_cannot_be_removed(): void
    {
        $student = $this->makeUser();
        $this->withBearer($student)->getJson('/api/users')->assertForbidden();
        $entry = $this->refusals()->sole();

        $this->asGuest()->getJson('/api/admin/audit-logs')->assertUnauthorized();
        $this->withBearer($student)->getJson('/api/admin/audit-logs')->assertForbidden();
        $this->withBearer($this->makeUser('instructor'))->getJson("/api/admin/audit-logs/{$entry->id}")->assertForbidden();

        $admin = $this->makeUser('admin');
        $this->withBearer($admin)->getJson('/api/admin/audit-logs?event=' . AdminRefusals::EVENT)
            ->assertOk()
            // Newest first: the instructor's and student's refused reads, the signed-out one, the first.
            ->assertJsonPath('total', 4)
            ->assertJsonPath('data.0.context.reason', AdminRefusals::MISSING_PERMISSION)
            ->assertJsonPath('data.2.context.reason', AdminRefusals::UNAUTHENTICATED);
        $this->withBearer($admin)->deleteJson("/api/admin/audit-logs/{$entry->id}")->assertStatus(405);

        $this->expectException(\LogicException::class);
        $entry->delete();
    }
}
