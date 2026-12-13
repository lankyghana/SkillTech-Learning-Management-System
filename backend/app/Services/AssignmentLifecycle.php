<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\CourseMembers;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * What it means for an assignment to be a draft, published, closed or archived (#69).
 *
 *  - draft:     only its teachers see it. Students cannot reach it, even by its address.
 *  - published: students of the course see it and may submit (within its opening time and
 *               deadline, see Assignment::acceptsSubmissions).
 *  - closed:    still listed, but takes no new work. Everything handed in, and every grade, stays.
 *  - archived:  gone from active lists. Submissions and grades are kept untouched; a student who
 *               handed work in can still open it to read their feedback.
 *
 * Allowed moves: draft to published; published to closed; closed back to published (reopen); any
 * of draft, published or closed to archived. Archived is final. Asking for the state an
 * assignment is already in changes nothing and writes no record.
 */
final class AssignmentLifecycle
{
    private const MOVES = [
        Assignment::STATUS_PUBLISHED => [Assignment::STATUS_DRAFT, Assignment::STATUS_CLOSED],
        Assignment::STATUS_CLOSED => [Assignment::STATUS_PUBLISHED],
        Assignment::STATUS_ARCHIVED => [Assignment::STATUS_DRAFT, Assignment::STATUS_PUBLISHED, Assignment::STATUS_CLOSED],
    ];

    /** @throws AssignmentTransitionRefused */
    public function move(string $assignmentId, string $to, User $actor): Assignment
    {
        return DB::transaction(function () use ($assignmentId, $to, $actor) {
            // Holds the row, so a submission in progress finishes before the state changes.
            $assignment = Assignment::query()->lockForUpdate()->findOrFail($assignmentId);
            $from = $assignment->status;

            if ($from === $to) {
                return $assignment;
            }

            if (! in_array($from, self::MOVES[$to] ?? [], true)) {
                throw new AssignmentTransitionRefused(
                    "An assignment that is {$from} cannot be made {$to}.",
                    'ASSIGNMENT_STATE_INVALID',
                );
            }

            if ($to === Assignment::STATUS_PUBLISHED && $assignment->course_id === null) {
                throw new AssignmentTransitionRefused(
                    'Choose a course before publishing: students only see assignments of their courses.',
                    'ASSIGNMENT_NEEDS_COURSE',
                );
            }

            $firstPublication = $to === Assignment::STATUS_PUBLISHED && $assignment->published_at === null;
            $before = ['status' => $from];

            $assignment->forceFill(match ($to) {
                Assignment::STATUS_PUBLISHED => ['status' => $to, 'published_at' => $assignment->published_at ?? now(), 'closed_at' => null],
                Assignment::STATUS_CLOSED => ['status' => $to, 'closed_at' => now()],
                default => ['status' => $to],
            })->save();

            AuditTrail::log("assignment.{$to}", $actor, 'assignment', (string) $assignment->id, before: $before, after: ['status' => $to, 'course_id' => $assignment->course_id]);

            if ($firstPublication) {
                $this->tellStudents($assignment);
            }

            return $assignment;
        });
    }

    private function tellStudents(Assignment $assignment): void
    {
        Notifier::send(
            CourseMembers::students((string) $assignment->course_id)->get(),
            NotificationType::AssignmentPublished,
            'New assignment: ' . $assignment->title,
            $assignment->due_at ? 'Due ' . $assignment->due_at->toDayDateTimeString() . '.' : null,
            subject: $assignment,
            link: '/dashboard/assignments',
        );
    }
}
