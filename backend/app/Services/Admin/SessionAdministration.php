<?php

namespace App\Services\Admin;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\EnrollmentStatus;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Administrator changes to live sessions: scheduling, rescheduling and cancelling. */
final class SessionAdministration
{
    /** The courses a session can be scheduled for: the ones students can see. */
    public static function availableCourses()
    {
        return Course::query()->published()->orderBy('title');
    }

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): CourseSession
    {
        return DB::transaction(function () use ($actor, $data) {
            // A draft or archived course has no students to tell and nothing for them to see.
            $course = self::availableCourses()->whereKey($data['course_id'])->first();
            if ($course === null) {
                throw ValidationException::withMessages(['course_id' => ['Choose a published course.']]);
            }

            $session = CourseSession::query()->create([
                'course_id' => $course->id,
                'title' => trim($data['title']),
                'description' => $this->text($data['description'] ?? null),
                'meeting_link' => $data['meeting_link'],
                'scheduled_at' => $this->time($data['scheduled_at']),
                'duration_minutes' => $data['duration_minutes'] ?? 60,
                'status' => CourseSession::SCHEDULED,
            ]);

            AuditTrail::log('session.created', $actor, 'course_session', $session->id, after: $this->snapshot($session) + ['course_id' => $course->id]);

            $this->tell($session, $course, 'New live session: ' . $session->title, $this->when($session));

            return $session;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $actor, string $id, array $data): CourseSession
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            /** @var CourseSession $session */
            $session = CourseSession::query()->lockForUpdate()->findOrFail($id);
            $before = $this->snapshot($session);

            foreach (['title', 'meeting_link', 'duration_minutes', 'status'] as $field) {
                if (array_key_exists($field, $data)) {
                    $session->{$field} = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }
            if (array_key_exists('description', $data)) {
                $session->description = $this->text($data['description']);
            }
            if (array_key_exists('scheduled_at', $data)) {
                $moved = $this->time($data['scheduled_at']);
                if (! $moved->equalTo($session->scheduled_at)) {
                    // Moving a session to a time that has passed would tell students it already happened.
                    if (! $moved->isFuture()) {
                        throw ValidationException::withMessages(['scheduled_at' => ['Choose a time in the future.']]);
                    }
                    $session->scheduled_at = $moved;
                }
            }

            if (! $session->isDirty()) {
                return $session;
            }

            $notify = $session->isDirty(['scheduled_at', 'duration_minutes', 'meeting_link'])
                || ($session->isDirty('status') && $session->status === CourseSession::CANCELLED);
            $cancelled = $session->isDirty('status') && $session->status === CourseSession::CANCELLED;
            $session->save();

            AuditTrail::log(
                'session.updated', $actor, 'course_session', $session->id,
                before: $before, after: $this->snapshot($session) + ['course_id' => $session->course_id],
            );

            // A session that stays cancelled, or is marked completed, has nothing new to tell anyone.
            $quiet = $session->status === CourseSession::COMPLETED || ($session->status === CourseSession::CANCELLED && ! $cancelled);
            if ($notify && ! $quiet) {
                $this->tell(
                    $session,
                    $session->course,
                    ($cancelled ? 'Session cancelled: ' : 'Session changed: ') . $session->title,
                    $cancelled ? null : $this->when($session),
                );
            }

            return $session;
        });
    }

    /**
     * Tells the students enrolled in the course. Raised after the change commits, and a failure to
     * notify is reported without undoing the change.
     */
    private function tell(CourseSession $session, ?Course $course, string $title, ?string $body): void
    {
        $studentIds = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('course_id', $session->course_id)
            ->pluck('student_id')
            ->unique();

        User::query()->where('role', 'student')->whereIn('id', $studentIds)->chunkById(500, function ($students) use ($session, $course, $title, $body) {
            Notifier::send(
                $students,
                NotificationType::SessionScheduled,
                $title,
                trim(($course?->title ? $course->title . '. ' : '') . ($body ?? '')) ?: null,
                subject: $session,
                link: "/dashboard/courses/{$session->course_id}/session/{$session->id}",
            );
        });
    }

    private function when(CourseSession $session): string
    {
        return $session->scheduled_at->utc()->format('D j M Y, H:i') . ' UTC';
    }

    /** Stored in the application's zone, whatever offset the client sent. */
    private function time(mixed $value): Carbon
    {
        return Carbon::parse((string) $value)->setTimezone((string) config('app.timezone'));
    }

    private function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /** @return array<string, mixed> the fields that matter in the audit entry; never the whole row */
    private function snapshot(CourseSession $session): array
    {
        return [
            'title' => $session->title,
            'scheduled_at' => $session->scheduled_at?->toIso8601String(),
            'duration_minutes' => (int) $session->duration_minutes,
            'status' => $session->status,
            'meeting_link' => $session->meeting_link,
        ];
    }
}
