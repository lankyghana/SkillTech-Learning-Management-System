<?php

namespace App\Services\Admin;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\User;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Administrator changes to instructor assignments (#37, ADM-13).
 *
 * An assignment gives an instructor access to one course for a period: from `starts_on` up to and
 * including `ends_on` (open-ended when empty). Access is decided from these rows by
 * App\Support\InstructorScope, so every change here takes effect immediately.
 *
 * Rules:
 *  - Only an instructor account that is not restricted can be assigned.
 *  - One instructor cannot hold two overlapping periods on the same course.
 *  - Assignments are history: they are ended, never deleted. Ending a current assignment stops
 *    access from today; ending one that has not started cancels it (it never gives access).
 *  - Ended and cancelled assignments cannot be changed.
 *  - Every change is written to the audit trail in the same transaction.
 */
final class InstructorAssignments
{
    /**
     * @param  array{instructor_id: int, role?: string, starts_on: string, ends_on?: string|null, reason?: string|null}  $data
     */
    public function assign(User $actor, string $courseId, array $data): CourseInstructor
    {
        return DB::transaction(function () use ($actor, $courseId, $data) {
            $course = Course::query()->lockForUpdate()->findOrFail($courseId);
            $instructor = $this->assignableInstructor((int) $data['instructor_id']);

            $startsOn = Carbon::parse($data['starts_on'])->startOfDay();
            $endsOn = isset($data['ends_on']) ? Carbon::parse($data['ends_on'])->startOfDay() : null;
            $this->assertPeriod($startsOn, $endsOn);
            $this->assertNoOverlap((string) $course->getKey(), $instructor->getKey(), $startsOn, $endsOn);

            $assignment = CourseInstructor::query()->create([
                'course_id' => $course->getKey(),
                'instructor_id' => $instructor->getKey(),
                'role' => $data['role'] ?? CourseInstructor::ROLE_LEAD,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'assigned_by' => $actor->getKey(),
            ]);

            AuditTrail::log(
                'course_instructor.assigned', $actor, 'course_instructor', $assignment->getKey(),
                after: $this->snapshot($assignment),
                reason: $data['reason'] ?? null,
                context: ['course_id' => (string) $course->getKey()],
                subject: $instructor,
            );

            return $assignment;
        });
    }

    /**
     * Change the role or the period of an assignment that has not ended.
     *
     * @param  array{role?: string, starts_on?: string, ends_on?: string|null, reason?: string|null}  $data
     */
    public function update(User $actor, string $id, array $data): CourseInstructor
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $assignment = $this->changeable($id);
            $before = $this->snapshot($assignment);

            $startsOn = array_key_exists('starts_on', $data)
                ? Carbon::parse($data['starts_on'])->startOfDay()
                : $assignment->starts_on->copy();
            $endsOn = array_key_exists('ends_on', $data)
                ? ($data['ends_on'] ? Carbon::parse($data['ends_on'])->startOfDay() : null)
                : $assignment->ends_on?->copy();
            $this->assertPeriod($startsOn, $endsOn);

            // Moving the start of an assignment that is already running would rewrite history.
            $startChanged = ! $startsOn->equalTo($assignment->starts_on);
            if ($startChanged && $assignment->status() === CourseInstructor::STATUS_CURRENT) {
                throw new Refused(409, 'ASSIGNMENT_ALREADY_STARTED', 'This assignment has already started, so its start date cannot be changed. End it and create a new one instead.');
            }

            $this->assertNoOverlap((string) $assignment->course_id, $assignment->instructor_id, $startsOn, $endsOn, (string) $assignment->getKey());

            $assignment->role = $data['role'] ?? $assignment->role;
            $assignment->starts_on = $startsOn;
            $assignment->ends_on = $endsOn;
            $assignment->save();

            AuditTrail::log(
                'course_instructor.updated', $actor, 'course_instructor', $assignment->getKey(),
                before: $before,
                after: $this->snapshot($assignment),
                reason: $data['reason'] ?? null,
                context: ['course_id' => (string) $assignment->course_id],
                subject: $assignment->instructor,
            );

            return $assignment;
        });
    }

    /**
     * End an assignment now. A current one gives no access from today (it ends yesterday); an
     * upcoming one is cancelled (it ends the day before it starts, so it never gives access).
     */
    public function end(User $actor, string $id, ?string $reason = null): CourseInstructor
    {
        return DB::transaction(function () use ($actor, $id, $reason) {
            $assignment = $this->changeable($id);
            $before = $this->snapshot($assignment);

            $assignment->ends_on = $assignment->status() === CourseInstructor::STATUS_UPCOMING
                ? $assignment->starts_on->copy()->subDay()
                : now()->startOfDay()->subDay();
            $assignment->save();

            AuditTrail::log(
                'course_instructor.ended', $actor, 'course_instructor', $assignment->getKey(),
                before: $before,
                after: $this->snapshot($assignment),
                reason: $reason,
                context: ['course_id' => (string) $assignment->course_id],
                subject: $assignment->instructor,
            );

            return $assignment;
        });
    }

    private function assignableInstructor(int $userId): User
    {
        $user = User::query()->find($userId);

        if (! $user || ! $user->isInstructor()) {
            throw new Refused(422, 'NOT_AN_INSTRUCTOR', 'Only instructor accounts can be assigned to a course.', ['instructor_id' => $userId]);
        }
        if ($user->isAccountRestricted()) {
            throw new Refused(409, 'INSTRUCTOR_ACCOUNT_RESTRICTED', 'This instructor account is restricted, so it cannot be assigned to a course.', ['instructor_id' => $userId]);
        }

        return $user;
    }

    /** The assignment, locked, if it can still be changed (it has not ended or been cancelled). */
    private function changeable(string $id): CourseInstructor
    {
        /** @var CourseInstructor $assignment */
        $assignment = CourseInstructor::query()->with('instructor')->lockForUpdate()->findOrFail($id);

        if (in_array($assignment->status(), [CourseInstructor::STATUS_ENDED, CourseInstructor::STATUS_CANCELLED], true)) {
            throw new Refused(409, 'ASSIGNMENT_ENDED', 'This assignment has already ended. It is kept as history and cannot be changed.', ['status' => $assignment->status()]);
        }

        return $assignment;
    }

    private function assertPeriod(Carbon $startsOn, ?Carbon $endsOn): void
    {
        if ($endsOn !== null && $endsOn->lt($startsOn)) {
            throw new Refused(422, 'INVALID_ASSIGNMENT_PERIOD', 'The end date must be on or after the start date.');
        }
    }

    /** One instructor holds at most one assignment to a course on any day. */
    private function assertNoOverlap(string $courseId, int $instructorId, Carbon $startsOn, ?Carbon $endsOn, ?string $ignoreId = null): void
    {
        $clash = CourseInstructor::query()
            ->where('course_id', $courseId)
            ->where('instructor_id', $instructorId)
            ->notCancelled()
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn->toDateString()))
            ->when($endsOn, fn ($query) => $query->where('starts_on', '<=', $endsOn->toDateString()))
            ->first();

        if ($clash) {
            throw new Refused(409, 'ASSIGNMENT_OVERLAP', 'This instructor is already assigned to this course for part of that period.', ['conflicting_assignment_id' => (string) $clash->getKey()]);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(CourseInstructor $assignment): array
    {
        return [
            'course_id' => (string) $assignment->course_id,
            'instructor_id' => $assignment->instructor_id,
            'role' => $assignment->role,
            'starts_on' => $assignment->starts_on?->toDateString(),
            'ends_on' => $assignment->ends_on?->toDateString(),
        ];
    }
}
