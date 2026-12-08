<?php

namespace App\Services\Admin;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\User;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Administrator changes to cohorts and to what belongs to them (#34).
 *
 * Rules:
 *  - A cohort is draft, active or archived. Draft can be activated; draft and active can be
 *    archived. Nothing is deleted, and an archived cohort cannot be changed at all.
 *  - A course can only be removed while no enrolment of the cohort is for it.
 *  - An enrolment can only join a cohort that offers its course, and belongs to one cohort at a
 *    time. Only `enrollments.cohort_id` changes: its status, money and history are never touched.
 *  - Every change is written to the audit trail in the same transaction.
 *
 * Every change locks the cohort row as the first statement of its transaction, so that what is read
 * after it (its state, courses and members) cannot change underneath: an archive, a course removal
 * and an enrolment joining the same cohort happen one after another.
 */
final class CohortAdministration
{
    private const FIELDS = ['code', 'name', 'description', 'starts_on', 'ends_on'];

    /** @param  array<string, mixed>  $data  validated cohort fields */
    public function create(User $actor, array $data): Cohort
    {
        return $this->refusingDuplicateCode(fn () => DB::transaction(function () use ($actor, $data) {
            $cohort = Cohort::query()->create(array_intersect_key($data, array_flip(self::FIELDS)) + [
                'status' => Cohort::STATUS_DRAFT,
            ]);

            AuditTrail::log('cohort.created', $actor, 'cohort', $cohort->getKey(), after: $this->snapshot($cohort));

            return $cohort;
        }));
    }

    /** @param  array<string, mixed>  $data  only the fields to change */
    public function update(User $actor, string $id, array $data): Cohort
    {
        return $this->refusingDuplicateCode(fn () => DB::transaction(function () use ($actor, $id, $data) {
            $cohort = $this->changeable($id);
            $before = $this->snapshot($cohort);

            $cohort->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            // Checked on the result, because a request may change only one of the two dates.
            if ($cohort->ends_on !== null && Carbon::parse($cohort->ends_on)->lt($cohort->starts_on)) {
                throw new Refused(422, 'INVALID_COHORT_PERIOD', 'The end date must be on or after the start date.');
            }

            if ($cohort->isDirty()) {
                $cohort->save();
                $after = $this->snapshot($cohort);
                $changed = array_keys(array_diff_assoc($after, $before));
                AuditTrail::log(
                    'cohort.updated', $actor, 'cohort', $cohort->getKey(),
                    before: array_intersect_key($before, array_flip($changed)),
                    after: array_intersect_key($after, array_flip($changed)),
                );
            }

            return $cohort;
        }));
    }

    public function activate(User $actor, string $id): Cohort
    {
        return DB::transaction(function () use ($actor, $id) {
            $cohort = $this->locked($id);

            if ($cohort->status !== Cohort::STATUS_DRAFT) {
                throw new Refused(409, 'INVALID_STATE', "A cohort that is {$cohort->status} cannot be activated.", ['status' => $cohort->status]);
            }

            $cohort->forceFill(['status' => Cohort::STATUS_ACTIVE])->save();

            AuditTrail::log(
                'cohort.activated', $actor, 'cohort', $cohort->getKey(),
                before: ['status' => Cohort::STATUS_DRAFT],
                after: ['status' => Cohort::STATUS_ACTIVE],
            );

            return $cohort;
        });
    }

    public function archive(User $actor, string $id, string $reason): Cohort
    {
        return DB::transaction(function () use ($actor, $id, $reason) {
            $cohort = $this->locked($id);

            if ($cohort->status === Cohort::STATUS_ARCHIVED) {
                throw new Refused(409, 'INVALID_STATE', 'This cohort is already archived.', ['status' => $cohort->status]);
            }

            $from = $cohort->status;
            $cohort->archive();

            AuditTrail::log(
                'cohort.archived', $actor, 'cohort', $cohort->getKey(),
                before: ['status' => $from],
                after: ['status' => Cohort::STATUS_ARCHIVED],
                reason: $reason,
            );

            return $cohort;
        });
    }

    public function addCourse(User $actor, string $id, string $courseId): Cohort
    {
        return DB::transaction(function () use ($actor, $id, $courseId) {
            $cohort = $this->changeable($id);
            $course = Course::query()->findOrFail($courseId);

            if ($cohort->courses()->whereKey($courseId)->exists()) {
                throw new Refused(409, 'ALREADY_IN_COHORT', 'This course is already part of the cohort.');
            }

            $cohort->courses()->attach($courseId, ['created_at' => now()]);

            AuditTrail::log(
                'cohort.course_added', $actor, 'cohort', $cohort->getKey(),
                context: ['course_id' => $courseId, 'course_title' => $course->title],
            );

            return $cohort;
        });
    }

    public function removeCourse(User $actor, string $id, string $courseId): Cohort
    {
        return DB::transaction(function () use ($actor, $id, $courseId) {
            $cohort = $this->changeable($id);
            $course = $cohort->courses()->whereKey($courseId)->first()
                ?? throw new Refused(404, 'NOT_IN_COHORT', 'This course is not part of the cohort.');

            // Withdrawn and completed enrolments count too: they are the cohort's history.
            $enrolments = $cohort->enrollments()->where('course_id', $courseId)->count();
            if ($enrolments > 0) {
                throw new Refused(409, 'COHORT_COURSE_HAS_ENROLLMENTS', 'Enrolments in this cohort are for this course, so it cannot be removed.', ['enrollments_count' => $enrolments]);
            }

            $cohort->courses()->detach($courseId);

            AuditTrail::log(
                'cohort.course_removed', $actor, 'cohort', $cohort->getKey(),
                context: ['course_id' => $courseId, 'course_title' => $course->title],
            );

            return $cohort;
        });
    }

    /**
     * Put enrolments into a cohort: all of them, or none if any one cannot join.
     *
     * @param  list<string>  $enrollmentIds
     */
    public function addEnrollments(User $actor, string $id, array $enrollmentIds, string $reason): int
    {
        return DB::transaction(function () use ($actor, $id, $enrollmentIds, $reason) {
            $cohort = $this->changeable($id);

            // Locked in a fixed order, so two requests for the same rows wait instead of deadlocking.
            $rows = DB::table('enrollments')->whereIn('id', $enrollmentIds)->orderBy('id')->lockForUpdate()
                ->get(['id', 'student_id', 'course_id', 'cohort_id']);

            if ($rows->count() !== count($enrollmentIds)) {
                throw new Refused(422, 'ENROLLMENT_NOT_FOUND', 'One of the chosen enrolments no longer exists.');
            }

            $courses = $cohort->courses()->pluck('courses.id')->map(fn ($value) => (string) $value)->all();

            foreach ($rows as $row) {
                if ($row->cohort_id !== null) {
                    $same = (string) $row->cohort_id === (string) $cohort->getKey();
                    throw new Refused(
                        409,
                        $same ? 'ALREADY_IN_COHORT' : 'ENROLLMENT_IN_ANOTHER_COHORT',
                        $same ? 'One of the chosen enrolments is already in this cohort.' : 'One of the chosen enrolments belongs to another cohort. Remove it from that cohort first.',
                        ['enrollment_id' => (string) $row->id],
                    );
                }
                if (! in_array((string) $row->course_id, $courses, true)) {
                    throw new Refused(422, 'COURSE_NOT_IN_COHORT', 'One of the chosen enrolments is for a course this cohort does not offer.', ['enrollment_id' => (string) $row->id]);
                }
            }

            $this->move($actor, $rows->all(), null, (string) $cohort->getKey(), $reason);

            return $rows->count();
        }, 3);
    }

    public function removeEnrollment(User $actor, string $id, string $enrollmentId, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $enrollmentId, $reason) {
            $cohort = $this->changeable($id);

            $row = DB::table('enrollments')->where('id', $enrollmentId)->lockForUpdate()
                ->first(['id', 'student_id', 'course_id', 'cohort_id']);

            if (! $row || (string) $row->cohort_id !== (string) $cohort->getKey()) {
                throw new Refused(404, 'NOT_IN_COHORT', 'This enrolment is not part of the cohort.');
            }

            $this->move($actor, [$row], (string) $cohort->getKey(), null, $reason);
        }, 3);
    }

    /** @param  list<object>  $rows  locked enrolment rows */
    private function move(User $actor, array $rows, ?string $from, ?string $to, string $reason): void
    {
        DB::table('enrollments')->whereIn('id', array_column($rows, 'id'))->update(['cohort_id' => $to, 'updated_at' => now()]);

        $students = User::query()->whereKey(array_column($rows, 'student_id'))->get()->keyBy('id');

        foreach ($rows as $row) {
            AuditTrail::log(
                'enrollment.cohort_changed', $actor, 'enrollment', (string) $row->id,
                before: ['cohort_id' => $from],
                after: ['cohort_id' => $to],
                reason: $reason,
                context: ['course_id' => (string) $row->course_id],
                subject: $students->get($row->student_id),
            );
        }
    }

    private function locked(string $id): Cohort
    {
        return Cohort::query()->lockForUpdate()->findOrFail($id);
    }

    private function changeable(string $id): Cohort
    {
        $cohort = $this->locked($id);

        if ($cohort->status === Cohort::STATUS_ARCHIVED) {
            throw new Refused(409, 'COHORT_ARCHIVED', 'This cohort is archived. It is kept as it was and cannot be changed.');
        }

        return $cohort;
    }

    /** The request checks for a taken code first; this catches two requests that both passed it. */
    private function refusingDuplicateCode(callable $change): Cohort
    {
        try {
            return $change();
        } catch (UniqueConstraintViolationException) {
            throw new Refused(409, 'DUPLICATE_COHORT_CODE', 'Another cohort already uses this code.');
        }
    }

    /** @return array<string, string|null> */
    private function snapshot(Cohort $cohort): array
    {
        return [
            'code' => $cohort->code,
            'name' => $cohort->name,
            'description' => $cohort->description,
            'starts_on' => $cohort->starts_on?->toDateString(),
            'ends_on' => $cohort->ends_on?->toDateString(),
        ];
    }
}
