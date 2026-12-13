<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Enrollment;
use App\Models\User;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Who an announcement is for, and its copies in people's notifications (#40).
 *
 * The two halves of the audience rule are kept side by side: recipients() answers "who is told
 * when it goes live", visibleTo() answers "what this student's dashboard shows now". The dashboard
 * reads the announcement itself, so an edit or a withdrawal shows there at once. A notification is
 * a copy, so refresh() and withdraw() keep it in step.
 */
final class AnnouncementDelivery
{
    /** An enrolment that makes its student a member of the course or cohort. */
    private const MEMBERSHIPS = [Enrollment::STATUS_ACTIVE, Enrollment::STATUS_COMPLETED];

    /**
     * Accounts that can use the platform now: the same rule as the `active.enrollment`
     * middleware, narrowed to the announcement's audience.
     */
    public function recipients(Announcement $announcement): Builder
    {
        $query = User::query()
            ->where(fn (Builder $q) => $q->whereNull('status')->orWhereIn('status', ['', 'pending', 'active']))
            ->where(fn (Builder $q) => $q->where('role', '<>', 'student')
                ->orWhere(fn (Builder $q) => $q->where('status', 'active')->where('has_active_enrollment', true)));

        $enrolled = fn (string $column, ?string $id) => DB::table('enrollments')
            ->where($column, $id)->whereIn('status', self::MEMBERSHIPS)->select('student_id');

        $audience = match ($announcement->audience) {
            Announcement::AUDIENCE_PLATFORM => $query,
            Announcement::AUDIENCE_STUDENTS => $query->where('role', 'student'),
            Announcement::AUDIENCE_INSTRUCTORS => $query->where('role', 'instructor'),
            Announcement::AUDIENCE_COHORT => $query->where('role', 'student')
                ->whereIn('id', $enrolled('cohort_id', $announcement->cohort_id)),
            Announcement::AUDIENCE_COURSE => $query->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('role', 'student')
                    ->whereIn('id', $enrolled('course_id', $announcement->course_id)))
                ->orWhere(fn (Builder $q) => $q->where('role', 'instructor')
                    ->whereIn('id', DB::table('course_instructors')
                        ->where('course_id', $announcement->course_id)
                        ->where('starts_on', '<=', now()->toDateString())
                        ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now()->toDateString()))
                        ->select('instructor_id')))),
            // An audience nobody has defined reaches nobody.
            default => $query->whereRaw('1 = 0'),
        };

        // An instructor does not need telling about their own announcement. Platform staff keep
        // receiving theirs, as they always have.
        $writtenByInstructor = $announcement->author_id !== null
            && DB::table('users')->where('id', $announcement->author_id)->where('role', 'instructor')->exists();

        return $writtenByInstructor ? $audience->where('id', '<>', $announcement->author_id) : $audience;
    }

    /** The live announcements one student may read, newest first. */
    public function visibleTo(User $student): Builder
    {
        $memberships = fn (string $column) => DB::table('enrollments')
            ->where('student_id', $student->id)->whereIn('status', self::MEMBERSHIPS)
            ->whereNotNull($column)->select($column);

        return Announcement::query()
            ->inPhase(Announcement::LIVE)
            ->where(fn (Builder $q) => $q
                ->whereIn('audience', [Announcement::AUDIENCE_PLATFORM, Announcement::AUDIENCE_STUDENTS])
                ->orWhere(fn (Builder $q) => $q->where('audience', Announcement::AUDIENCE_COHORT)
                    ->whereIn('cohort_id', $memberships('cohort_id')))
                ->orWhere(fn (Builder $q) => $q->where('audience', Announcement::AUDIENCE_COURSE)
                    ->whereIn('course_id', $memberships('course_id'))))
            ->orderByDesc('publish_at')
            ->orderBy('id');
    }

    /**
     * Notify the audience of a live announcement, once. The row lock and `notified_at` make a
     * publish and the scheduled run safe against each other, and one transaction means a failure
     * leaves nothing half sent for the next run to repeat.
     *
     * @return int how many notifications were stored
     */
    public function deliver(string $announcementId): int
    {
        return DB::transaction(function () use ($announcementId) {
            $announcement = Announcement::query()->lockForUpdate()->find($announcementId);

            if (! $announcement || $announcement->notified_at !== null || $announcement->phase() !== Announcement::LIVE) {
                return 0;
            }

            $sent = 0;
            $this->recipients($announcement)->chunkById(200, function ($recipients) use ($announcement, &$sent) {
                foreach ($recipients as $recipient) {
                    $sent += Notifier::create(
                        $recipient,
                        NotificationType::AnnouncementPublished,
                        $announcement->title,
                        $announcement->content,
                        subject: $announcement,
                        // Only the student dashboard has an announcements card.
                        link: $recipient->isStudent() ? '/dashboard' : null,
                    ) ? 1 : 0;
                }
            });

            $announcement->forceFill(['notified_at' => now()])->save();

            return $sent;
        });
    }

    /**
     * Deliver everything that has gone live and was not yet delivered: scheduled announcements,
     * and any whose delivery failed when it was published.
     *
     * @return array{announcements: int, notifications: int, failed: int}
     */
    public function deliverDue(): array
    {
        $result = ['announcements' => 0, 'notifications' => 0, 'failed' => 0];

        $due = Announcement::query()->inPhase(Announcement::LIVE)->whereNull('notified_at')->pluck('id');

        foreach ($due as $id) {
            try {
                $result['notifications'] += $this->deliver((string) $id);
                $result['announcements']++;
            } catch (Throwable $e) {
                report($e);
                $result['failed']++;
            }
        }

        return $result;
    }

    /** Put the current wording into the copies already delivered. Dismissed ones stay dismissed. */
    public function refresh(Announcement $announcement): void
    {
        $this->copies($announcement)->update([
            'data->title' => $announcement->title,
            'data->body' => $announcement->content,
        ]);
    }

    /** Take back every copy. Publishing again afterwards delivers it afresh. */
    public function withdraw(Announcement $announcement): void
    {
        $this->copies($announcement)->delete();
        $announcement->forceFill(['notified_at' => null])->save();
    }

    private function copies(Announcement $announcement): Builder
    {
        return DatabaseNotification::query()
            ->where('type', NotificationType::AnnouncementPublished->value)
            ->where('data->subject->id', (string) $announcement->getKey());
    }
}
