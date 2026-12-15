<?php

namespace App\Services\Admin;

use App\Models\Enrollment;
use App\Models\Restriction;
use App\Models\User;
use App\Support\Admin\Refused;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An administrator restricting, and lifting the restriction on, a student's learning access (#33).
 * What a restriction blocks, and what it never does, is in docs/RESTRICTION_POLICY.md.
 *
 * A restriction is a record (App\Models\Restriction) plus the flag the access checks read
 * (enrollments.access_locked). Both change together, under the student's payment lock, so a payment
 * being confirmed at the same moment cannot interleave. Writing through the model is what produces
 * the audit entries (`restriction.applied`, `restriction.overridden`); nothing is deleted, and
 * neither enrolments, submissions, grades nor payments are touched.
 */
final class RestrictionAdministration
{
    /** The reasons an administrator may give a hold. The others are written by the system. */
    public const MANUAL_CATEGORIES = [Restriction::REASON_MANUAL, Restriction::REASON_POLICY];

    /**
     * Restricts one enrolment, or every enrolment the student still has.
     *
     * @param  array{enrollment_id?: ?string, student_id?: ?int, category?: ?string, reason: string}  $data
     * @return Collection<int, Restriction> the records created
     */
    public function apply(User $actor, array $data): Collection
    {
        $enrollmentId = $data['enrollment_id'] ?? null;
        $studentId = $enrollmentId !== null
            ? DB::table('enrollments')->where('id', $enrollmentId)->value('student_id')
            : ($data['student_id'] ?? null);

        if ($studentId === null) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [(string) $enrollmentId]);
        }

        return DB::transaction(function () use ($actor, $data, $enrollmentId, $studentId) {
            $student = StudentPaymentLock::acquire($studentId)
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$studentId]);

            if (! $student->isStudent()) {
                throw new Refused(422, 'NOT_A_STUDENT', 'Only a student can be restricted.');
            }

            $rows = DB::table('enrollments')
                ->where('student_id', $student->id)
                ->when($enrollmentId !== null, fn ($query) => $query->where('id', $enrollmentId))
                ->lockForUpdate()
                ->get();

            $created = collect();
            $skipped = [];

            foreach ($rows as $row) {
                if ($row->status === Enrollment::STATUS_WITHDRAWN) {
                    $skipped['ENROLLMENT_WITHDRAWN'] = 'The enrolment has ended, so there is no access to restrict.';

                    continue;
                }
                if ($this->heldByAnAdministrator((string) $row->id)) {
                    $skipped['ALREADY_RESTRICTED'] = 'This enrolment already has a restriction in force.';

                    continue;
                }

                $created->push(Restriction::query()->create([
                    'user_id' => $student->id,
                    'scope' => Restriction::SCOPE_ENROLLMENT,
                    'enrollment_id' => $row->id,
                    'reason' => $data['category'] ?? Restriction::REASON_MANUAL,
                    'note' => $data['reason'],
                    'release_condition' => Restriction::RELEASE_ADMIN_ONLY,
                    'restricted_at' => now(),
                    'restricted_by' => $actor->id,
                ]));

                DB::table('enrollments')->where('id', $row->id)->update(['access_locked' => true, 'updated_at' => now()]);
            }

            if ($created->isEmpty()) {
                // Asking for one enrolment says exactly why it could not be done.
                $code = array_key_first($skipped) ?? 'NOTHING_TO_RESTRICT';

                throw new Refused(409, $code, $skipped[$code] ?? 'This student has no enrolment to restrict.');
            }

            return $created;
        });
    }

    /**
     * Lifts a restriction, whoever or whatever placed it, and says why. The record is kept and the
     * student's access comes back at once, with everything they had intact.
     */
    public function release(User $actor, string $id, string $reason): Restriction
    {
        $studentId = Restriction::query()->whereKey($id)->value('user_id');
        if ($studentId === null) {
            throw (new ModelNotFoundException)->setModel(Restriction::class, [$id]);
        }

        return DB::transaction(function () use ($actor, $id, $reason, $studentId) {
            StudentPaymentLock::acquire($studentId);

            /** @var Restriction $restriction */
            $restriction = Restriction::query()->lockForUpdate()->findOrFail($id);

            if (! $restriction->isActive()) {
                throw new Refused(409, 'ALREADY_RELEASED', 'This restriction has already been lifted.', [
                    'released_at' => $restriction->released_at?->toIso8601String(),
                ]);
            }
            if ($restriction->scope === Restriction::SCOPE_ACCOUNT) {
                throw new Refused(409, 'ACCOUNT_RESTRICTION', 'This restriction is on the whole account. Reactivate the account instead.');
            }

            $restriction->release($actor, $reason);

            // Only an administrator's hold owns the flag. An automatic restriction is enforced through
            // its own record, and releasing it never touches a hold that is still in force.
            if ($restriction->release_condition === Restriction::RELEASE_ADMIN_ONLY && $restriction->enrollment_id !== null
                && ! $this->heldByAnAdministrator((string) $restriction->enrollment_id)) {
                DB::table('enrollments')->where('id', $restriction->enrollment_id)->update(['access_locked' => false, 'updated_at' => now()]);
            }

            return $restriction;
        });
    }

    private function heldByAnAdministrator(string $enrollmentId): bool
    {
        return Restriction::query()->active()
            ->where('enrollment_id', $enrollmentId)
            ->where('release_condition', Restriction::RELEASE_ADMIN_ONLY)
            ->exists();
    }
}
