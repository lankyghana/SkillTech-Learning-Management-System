<?php

namespace Tests\Feature\Admin;

use App\Models\Restriction;
use App\Models\SecurityAuditLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The list of audited actions in docs/AUDIT.md is real (#9): every route that changes something
 * for an administrator or instructor is accounted for, and the actions that module tests do not
 * cover are exercised here.
 */
class AuditCoverageTest extends AdminTestCase
{
    /** Every route that writes for staff, and the events it can produce. */
    private const ROUTES = [
        'POST api/courses' => ['course.created', 'course.published'],
        'PUT api/courses/{id}' => ['course.updated', 'course.published', 'course.unpublished'],
        'DELETE api/courses/{id}' => ['course.deleted'],
        'POST api/admin/courses/{id}/curriculum' => ['course.curriculum_replaced'],
        'POST api/courses/{courseId}/materials' => ['course.material.added'],
        'PUT api/courses/{courseId}/materials/order' => ['course.material.reordered'],
        'PUT api/courses/{courseId}/materials/{materialId}' => ['course.material.updated'],
        'POST api/courses/{courseId}/materials/{materialId}/file' => ['course.material.replaced'],
        'DELETE api/courses/{courseId}/materials/{materialId}' => ['course.material.removed'],
        'POST api/courses/{courseId}/quizzes' => ['quiz.created'],
        'PUT api/quizzes/{id}' => ['quiz.updated'],
        'DELETE api/quizzes/{id}' => ['quiz.deleted', 'quiz.archived'],
        'POST api/quizzes/{id}/publish' => ['quiz.published'],
        'POST api/quizzes/{id}/unpublish' => ['quiz.unpublished'],
        'POST api/quizzes/{id}/questions' => ['quiz.question.added'],
        'PUT api/quizzes/{id}/questions/order' => ['quiz.question.reordered'],
        'PUT api/quizzes/{id}/questions/{questionId}' => ['quiz.question.updated'],
        'DELETE api/quizzes/{id}/questions/{questionId}' => ['quiz.question.removed'],
        'POST api/courses/{courseId}/modules' => ['course.module.added'],
        'PUT api/courses/{courseId}/modules/order' => ['course.module.reordered'],
        'PUT api/courses/{courseId}/modules/{moduleId}' => ['course.module.updated'],
        'DELETE api/courses/{courseId}/modules/{moduleId}' => ['course.module.removed'],
        'POST api/courses/{courseId}/modules/{moduleId}/lessons' => ['course.lesson.added'],
        'PUT api/courses/{courseId}/modules/{moduleId}/lessons/order' => ['course.lesson.reordered'],
        'PUT api/courses/{courseId}/lessons/{lessonId}' => ['course.lesson.updated'],
        'DELETE api/courses/{courseId}/lessons/{lessonId}' => ['course.lesson.removed'],
        'POST api/admin/certificates/issue' => ['certificate.issued'],
        'POST api/users' => ['user.created', 'admin.invited'],
        'PUT api/users/{id}' => ['user.updated', 'user.role_changed', 'admin.invited', 'admin.demoted', 'admin.password_changed', 'admin.email_changed'],
        'PUT api/users/{id}/role' => ['user.role_changed', 'admin.invited', 'admin.demoted'],
        'POST api/users/bulk-role' => ['user.role_changed', 'admin.invited', 'admin.demoted'],
        'DELETE api/users/{id}' => ['user.deleted', 'admin.deleted'],
        'POST api/users/{id}/deactivate' => ['user.deactivated', 'admin.deactivated'],
        'POST api/users/{id}/reactivate' => ['user.reactivated', 'admin.reactivated', 'restriction.overridden'],
        'DELETE api/users/{id}/admin-invitation' => ['admin.invitation_revoked'],
        'POST api/admin/courses/{courseId}/instructors' => ['course_instructor.assigned'],
        'PUT api/admin/course-instructors/{id}' => ['course_instructor.updated'],
        'POST api/admin/course-instructors/{id}/end' => ['course_instructor.ended'],
        'POST api/admin/sessions' => ['session.created'],
        'PUT api/admin/sessions/{id}' => ['session.updated'],
        'POST api/admin/cohorts' => ['cohort.created'],
        'PUT api/admin/cohorts/{id}' => ['cohort.updated'],
        'POST api/admin/cohorts/{id}/activate' => ['cohort.activated'],
        'POST api/admin/cohorts/{id}/archive' => ['cohort.archived'],
        'POST api/admin/cohorts/{id}/courses' => ['cohort.course_added'],
        'DELETE api/admin/cohorts/{id}/courses/{courseId}' => ['cohort.course_removed'],
        'POST api/admin/cohorts/{id}/enrollments' => ['enrollment.cohort_changed'],
        'POST api/admin/cohorts/{id}/enrollments/{enrollmentId}/remove' => ['enrollment.cohort_changed'],
        'POST api/enrollments' => ['enrollment.created', 'enrollment.installments_issued', 'enrollment.installments_not_generated'],
        'PUT api/enrollments/{enrollment}' => ['enrollment.status_changed'],
        'DELETE api/enrollments/{enrollment}' => ['enrollment.deleted'],
        'POST api/enrollments/{enrollment}/installments' => ['enrollment.installments_issued'],
        'POST api/admin/installment-plans' => ['installment_plan.created'],
        'PUT api/admin/installment-plans/{id}' => ['installment_plan.updated'],
        'POST api/admin/installment-plans/{id}/activate' => ['installment_plan.activated'],
        'POST api/admin/installment-plans/{id}/deactivate' => ['installment_plan.deactivated'],
        'POST api/admin/discount-codes' => ['discount_code.created'],
        'PUT api/admin/discount-codes/{id}' => ['discount_code.updated'],
        'POST api/admin/discount-codes/{id}/activate' => ['discount_code.activated'],
        'POST api/admin/discount-codes/{id}/deactivate' => ['discount_code.deactivated'],
        'POST api/quiz-attempts/{id}/marks' => ['quiz.attempt_marked'],
        'POST api/quizzes/{id}/results/release' => ['quiz.results_released'],
        'POST api/assignments/{id}/publish' => ['assignment.published'],
        'POST api/assignments/{id}/close' => ['assignment.closed'],
        'POST api/assignments/{id}/archive' => ['assignment.archived'],
        'POST api/admin/notices' => ['notice.created'],
        'PUT api/admin/notices/{id}' => ['notice.updated'],
        'POST api/admin/notices/{id}/publish' => ['notice.published'],
        'POST api/admin/notices/{id}/unpublish' => ['notice.unpublished'],
        'POST api/admin/notices/{id}/resolve' => ['notice.resolved'],
        'POST api/admin/notices/{id}/archive' => ['notice.archived'],
        'DELETE api/admin/notices/{id}' => ['notice.deleted'],
        'POST api/admin/restrictions' => ['restriction.applied'],
        'POST api/admin/restrictions/{id}/release' => ['restriction.overridden'],
        'POST api/courses/{courseId}/announcements' => ['announcement.created'],
        'PUT api/announcements/{id}' => ['announcement.updated'],
        'POST api/announcements/{id}/publish' => ['announcement.published'],
        'POST api/announcements/{id}/unpublish' => ['announcement.unpublished'],
        'POST api/announcements/{id}/archive' => ['announcement.archived'],
        'POST api/admin/announcements' => ['announcement.created'],
        'PUT api/admin/announcements/{id}' => ['announcement.updated'],
        'POST api/admin/announcements/{id}/publish' => ['announcement.published'],
        'POST api/admin/announcements/{id}/unpublish' => ['announcement.unpublished'],
        'POST api/admin/announcements/{id}/archive' => ['announcement.archived'],
        'POST api/admin/payments/{id}/review' => ['payment.reviewed', 'payment.flagged'],
        'POST api/admin/payments/{id}/reverify' => ['payment.reverify_requested', 'payment.reverified'],
        'POST api/admin/payments/{id}/refunds' => ['payment.refund_recorded'],
        'PUT api/payment-gateway' => ['settings.payment_gateway_updated'],
        'PUT api/admin/settings' => ['settings.updated'],
        'PUT api/platform-settings/currency' => ['settings.updated'],
        'PUT api/platform-settings/enrollment-fee' => ['settings.updated'],
        // Added by #7 (PR #160); listed so that the two changes can merge in either order.
        'POST api/admin/notifications' => ['notification.sent'],
    ];

    /** Staff writes that deliberately have no entry. docs/AUDIT.md gives the reasons. */
    private const NOT_AUDITED = [
        'POST api/uploads',
        'POST api/assignments',
        'PUT api/assignments/{id}',
        'DELETE api/assignments/{id}',
        'POST api/submissions/{id}/grade',
        'POST api/submissions/{id}/grade/release',
        'POST api/assignments/{id}/grades/release',
    ];

    /** Events that no staff route produces. */
    private const OTHER_EVENTS = [
        'user.registered', 'admin.activated', 'admin.activation_refused', 'admin.invitation_not_delivered',
        'admin.created', 'admin.promoted', 'admin.password_reset', 'admin.change_refused', 'admin.access_refused',
        'restriction.applied', 'restriction.released',
        'enrollment.free_enrolled', 'enrollment.discount_enrolled',
        'payment.price_review_required', 'payment.received_on_withdrawn_enrollment', 'payment.verification_mismatch',
    ];

    private function entry(string $event): SecurityAuditLog
    {
        return SecurityAuditLog::query()->where('event', $event)->orderByDesc('id')->firstOrFail();
    }

    private function entries(string $event): int
    {
        return SecurityAuditLog::query()->where('event', $event)->count();
    }

    // ---- The list itself ----------------------------------------------------------------

    public function test_every_staff_write_route_is_accounted_for(): void
    {
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $methods = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS', 'PATCH']);
            $staff = array_intersect($route->gatherMiddleware(), ['permission:admin.manage', 'permission:teaching.manage']);

            if ($methods === [] || $staff === []) {
                continue;
            }

            foreach ($methods as $method) {
                $name = "{$method} {$route->uri()}";
                $this->assertTrue(
                    isset(self::ROUTES[$name]) || in_array($name, self::NOT_AUDITED, true),
                    "{$name} changes something but is not in the audit list. Record it, or say why not in docs/AUDIT.md.",
                );
                $checked++;
            }
        }

        $this->assertGreaterThan(40, $checked);
    }

    public function test_every_listed_event_and_every_event_in_the_code_is_documented(): void
    {
        $docs = (string) file_get_contents(base_path('../docs/AUDIT.md'));
        $listed = array_unique(array_merge(self::OTHER_EVENTS, ...array_values(self::ROUTES)));

        // Event names written out in the code. Names built at run time are in the lists above.
        $source = '';
        foreach ([app_path(), database_path('seeders')] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $source .= file_get_contents($file->getPathname());
            }
        }
        $source .= file_get_contents(base_path('routes/console.php'));
        preg_match_all("/(?:AuditTrail::(?:log|record|recordRefusal)\(|\\\$record\()\s*'([a-z_]+(?:\.[a-z_]+)+)'/", $source, $found);

        $this->assertNotEmpty($found[1]);

        foreach (array_unique(array_merge($listed, $found[1])) as $event) {
            $this->assertStringContainsString("`{$event}`", $docs, "{$event} is not documented in docs/AUDIT.md.");
        }
    }

    public function test_no_route_can_change_or_remove_the_audit_log(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'audit')) {
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }
    }

    public function test_either_date_filter_works_on_its_own(): void
    {
        $this->asAdmin()->getJson('/api/admin/audit-logs?from=2026-01-01')->assertOk();
        $this->asAdmin()->getJson('/api/admin/audit-logs?to=2026-01-01')->assertOk();
    }

    // ---- Accounts and roles -------------------------------------------------------------

    public function test_registration_is_recorded_with_the_person_as_actor_and_subject(): void
    {
        $this->asGuest()->postJson('/api/register', [
            'name' => 'New Student', 'email' => 'new@example.com', 'phone' => '+233241234567', 'password' => 'password1',
        ])->assertCreated();

        $entry = $this->entry('user.registered');
        $this->assertSame(['new@example.com', 'new@example.com'], [$entry->actor_email, $entry->subject_email]);
        $this->assertSame('student', $entry->context['after']['role']);
        $this->assertStringNotContainsString('password1', (string) json_encode($entry->context));
    }

    public function test_a_role_changed_by_editing_the_user_is_recorded_as_a_role_change(): void
    {
        $user = $this->makeUser('student');

        $this->asAdmin()->putJson("/api/users/{$user->id}", ['role' => 'instructor'])->assertOk();

        $entry = $this->entry('user.role_changed');
        $this->assertSame([$this->admin->id, $user->id], [$entry->actor_id, $entry->subject_id]);
        $this->assertSame([['role' => 'student'], ['role' => 'instructor']], [$entry->context['before'], $entry->context['after']]);

        $this->asAdmin()->putJson("/api/users/{$user->id}", ['name' => 'Renamed'])->assertOk();
        $this->assertSame(1, $this->entries('user.role_changed'));
    }

    // ---- Course publication, certificates and teaching content --------------------------

    public function test_publishing_and_unpublishing_a_course_have_their_own_entries(): void
    {
        $id = (string) $this->priced(['published' => false, 'status' => 'draft'])->id;

        $this->asAdmin()->putJson("/api/courses/{$id}", ['published' => true])->assertOk();
        $this->assertSame([$this->admin->id, $id], [$this->entry('course.published')->actor_id, $this->entry('course.published')->target_id]);
        $this->assertSame(['status' => 'draft', 'published' => false], $this->entry('course.published')->context['before']);

        $this->asAdmin()->putJson("/api/courses/{$id}", ['title' => 'Renamed'])->assertOk();
        $this->assertSame([1, 0], [$this->entries('course.published'), $this->entries('course.unpublished')]);

        $this->asAdmin()->putJson("/api/courses/{$id}", ['status' => 'archived'])->assertOk();
        $this->assertSame('archived', $this->entry('course.unpublished')->context['after']['status']);
    }

    public function test_a_course_published_as_it_is_created_is_recorded(): void
    {
        $this->asAdmin()->postJson('/api/courses', [
            'title' => 'Live from the start', 'description' => 'Text', 'start_date' => now()->addWeek()->toDateString(), 'published' => true,
        ])->assertCreated();

        $this->assertSame(1, $this->entries('course.published'));
    }

    public function test_issuing_a_certificate_is_recorded_once(): void
    {
        $student = $this->makeUser();
        $course = $this->priced();
        $this->enrolment($student, $course, ['payment_status' => 'paid']);
        $body = ['student_id' => $student->id, 'course_id' => (string) $course->id];

        $this->asAdmin()->postJson('/api/admin/certificates/issue', $body)->assertCreated();
        $this->asAdmin()->postJson('/api/admin/certificates/issue', $body)->assertCreated();

        $this->assertSame(1, $this->entries('certificate.issued'));
        $this->assertSame([$this->admin->id, $student->id], [$this->entry('certificate.issued')->actor_id, $this->entry('certificate.issued')->subject_id]);
    }

    public function test_changes_to_learning_materials_are_recorded(): void
    {
        Storage::fake('local');
        $base = '/api/courses/' . $this->priced()->id . '/materials';
        $link = fn (string $title) => $this->asAdmin()->postJson($base, ['title' => $title, 'url' => 'https://example.com/a'])->assertCreated()->json('data.id');
        $first = $link('One');
        $second = $link('Two');

        $this->asAdmin()->putJson("{$base}/{$first}", ['title' => 'Renamed'])->assertOk();
        $this->asAdmin()->putJson("{$base}/order", ['ids' => [$second, $first]])->assertOk();

        $file = $this->asAdmin()->post($base, ['title' => 'File', 'file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->asAdmin()->post("{$base}/{$file}/file", ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame([1, 1, 1], [
            $this->entries('course.material.updated'),
            $this->entries('course.material.reordered'),
            $this->entries('course.material.replaced'),
        ]);
    }

    public function test_changes_to_an_announcement_and_an_installment_plan_are_recorded(): void
    {
        $announcement = $this->asAdmin()->postJson('/api/admin/announcements', ['title' => 'Holiday', 'content' => 'Closed Friday.', 'audience' => 'platform'])
            ->assertCreated()->json('data.id');
        $this->asAdmin()->putJson("/api/admin/announcements/{$announcement}", ['title' => 'Closed'])->assertOk();

        $plan = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $this->priced()->id,
            'name' => 'Two parts',
            'grace_days' => 5,
            'items' => [
                ['amount_minor' => 50000, 'due_on' => now()->addDays(30)->toDateString()],
                ['amount_minor' => 50000, 'due_on' => now()->addDays(60)->toDateString()],
            ],
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['name' => 'Two halves'])->assertOk();

        $this->assertSame([1, 1], [$this->entries('announcement.updated'), $this->entries('installment_plan.updated')]);
    }

    // ---- Restrictions -------------------------------------------------------------------

    private function restrict(array $overrides = []): Restriction
    {
        return Restriction::create(array_merge([
            'user_id' => $this->makeUser()->id,
            'scope' => Restriction::SCOPE_ACCOUNT,
            'reason' => Restriction::REASON_MANUAL,
            'note' => 'Fees agreed but not paid',
            'release_condition' => Restriction::RELEASE_ADMIN_ONLY,
            'restricted_at' => now(),
            'restricted_by' => $this->admin->id,
        ], $overrides));
    }

    public function test_applying_and_overriding_a_restriction_name_the_administrator_and_the_reason(): void
    {
        $restriction = $this->restrict();

        $applied = $this->entry('restriction.applied');
        $this->assertSame(
            [$this->admin->id, $restriction->user_id, $restriction->id, 'Fees agreed but not paid'],
            [$applied->actor_id, $applied->subject_id, $applied->target_id, $applied->reason],
        );
        $this->assertSame('manual', $applied->context['restriction_reason']);

        $restriction->release($this->admin, 'Payment promised in writing');

        $overridden = $this->entry('restriction.overridden');
        $this->assertSame(
            [$this->admin->id, $restriction->user_id, 'Payment promised in writing', 'admin_override'],
            [$overridden->actor_id, $overridden->subject_id, $overridden->reason, $overridden->context['after']['release_type']],
        );
        $this->assertSame(0, $this->entries('restriction.released'));
    }

    public function test_an_override_without_a_reason_is_refused(): void
    {
        $restriction = $this->restrict();

        try {
            $restriction->release($this->admin, '   ');
            $this->fail('An override without a reason was accepted.');
        } catch (InvalidArgumentException) {
        }

        $this->assertTrue($restriction->fresh()->isActive());
        $this->assertSame(0, $this->entries('restriction.overridden'));
    }

    public function test_a_release_by_the_system_is_recorded_once_and_a_restriction_is_never_deleted(): void
    {
        $restriction = $this->restrict(['restricted_by' => null, 'reason' => Restriction::REASON_OVERDUE_INSTALLMENT]);
        $this->assertNull($this->entry('restriction.applied')->actor_id);

        $restriction->release();
        $restriction->release($this->admin, 'Too late');

        $released = $this->entry('restriction.released');
        $this->assertSame([null, 'condition_met'], [$released->actor_id, $released->context['after']['release_type']]);
        $this->assertSame([1, 0], [$this->entries('restriction.released'), $this->entries('restriction.overridden')]);

        $this->expectException(LogicException::class);
        $restriction->delete();
    }

    public function test_reactivating_an_account_records_the_override_of_its_restriction(): void
    {
        $student = $this->makeUser('student', ['status' => 'suspended']);
        $this->restrict(['user_id' => $student->id]);

        $this->asAdmin()->postJson("/api/users/{$student->id}/reactivate", ['reason' => 'Returned to study'])->assertOk();

        $entry = $this->entry('restriction.overridden');
        $this->assertSame([$this->admin->id, $student->id, 'Returned to study', 'api'], [$entry->actor_id, $entry->subject_id, $entry->reason, $entry->source]);
    }

    public function test_no_restriction_is_kept_without_its_audit_entry(): void
    {
        $student = $this->makeUser();
        DB::statement('DROP TABLE security_audit_logs');

        try {
            $this->restrict(['user_id' => $student->id]);
            $this->fail('The restriction was saved without its record.');
        } catch (Throwable) {
        }

        $this->assertSame(0, DB::table('restrictions')->count());
    }

    private function pdf(): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'aud');
        file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return new UploadedFile($path, 'week.pdf', null, null, true);
    }
}
