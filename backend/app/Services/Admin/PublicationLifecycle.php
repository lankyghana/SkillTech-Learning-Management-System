<?php

namespace App\Services\Admin;

use App\Models\Announcement;
use App\Models\Course;
use App\Models\Notice;
use App\Models\User;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rules notices and announcements share: how they move between draft, published, unpublished
 * and archived, what may be edited once something was published, and how schedule dates are checked.
 *
 * Nothing here delivers anything. Publishing changes what the record says. Announcements are
 * delivered by App\Services\AnnouncementDelivery (#40). A student reads the live notices placed
 * on their own account (#62); course-wide and all-student notices are not shown to anyone yet.
 *
 * @phpstan-type Item Notice|Announcement
 */
final class PublicationLifecycle
{
    /**
     * @param  class-string<Notice|Announcement>  $class
     * @param  list<string>  $editableOnceLive  fields that may still change after people have seen it
     */
    public function __construct(
        private readonly string $class,
        private readonly string $kind,
        private readonly array $editableOnceLive = ['expires_at'],
    ) {}

    public static function forNotices(): self
    {
        return new self(Notice::class, 'notice');
    }

    public static function forAnnouncements(): self
    {
        // The wording can be corrected after publication (#40); who it went to and when it began cannot.
        return new self(Announcement::class, 'announcement', ['title', 'content', 'expires_at']);
    }

    /**
     * @param  callable(Model): void|null  $check  extra refusal rules, run under the lock before the change
     */
    public function publish(User $actor, string $id, ?string $reason, ?callable $check = null): Model
    {
        return $this->move($actor, $id, 'published', $reason, function (Model $item) use ($check) {
            if ($item->expires_at !== null && $item->expires_at->lte(now())) {
                throw new Refused(422, 'ALREADY_EXPIRED', 'The expiry date has already passed. Change it before publishing.', ['expires_at' => $item->expires_at->toIso8601String()]);
            }
            if ($check) {
                $check($item);
            }

            $item->status = $this->class::PUBLISHED;
            $item->published_at ??= now();
            // Publishing with no schedule means "now". A future publish_at stays: the item goes live then.
            $item->publish_at ??= now();
            $item->unpublished_at = null;
        });
    }

    public function unpublish(User $actor, string $id, ?string $reason): Model
    {
        return $this->move($actor, $id, 'unpublished', $reason, function (Model $item) {
            $item->status = $this->class::UNPUBLISHED;
            $item->unpublished_at = now();
        });
    }

    /**
     * Notices only. The matter is dealt with: the notice stops counting as something to act on, and
     * stays readable as history. A notice that nobody can see yet has nothing to resolve.
     */
    public function resolve(User $actor, string $id, ?string $reason): Model
    {
        return $this->move($actor, $id, 'resolved', $reason, function (Model $item) {
            if ($item->phase() === $this->class::SCHEDULED) {
                throw new Refused(409, 'NOT_YET_LIVE', "This {$this->kind} has not started yet, so there is nothing to resolve. Unpublish it or change its dates.", ['phase' => $item->phase()]);
            }

            $item->status = $this->class::RESOLVED;
            // From now on it is no longer in front of the student. The same field ends an unpublished one.
            $item->unpublished_at = now();
        });
    }

    public function archive(User $actor, string $id, ?string $reason): Model
    {
        return $this->move($actor, $id, 'archived', $reason, function (Model $item) {
            $item->status = $this->class::ARCHIVED;
        });
    }

    /**
     * Refuses an edit that the item's state does not allow: nothing once archived, and once it has
     * been live only the fields in $editableOnceLive. A notice keeps its wording (it is corrected
     * by archiving and writing a new one, not by rewriting history). An item that is only scheduled
     * has not been seen yet and stays fully editable.
     *
     * @param  list<string>  $fields  the fields the request is trying to change
     */
    public function assertEditable(Model $item, array $fields): void
    {
        if ($item->status === $this->class::ARCHIVED) {
            throw new Refused(409, 'PUBLICATION_ARCHIVED', "An archived {$this->kind} cannot be edited.", ['status' => $item->status]);
        }

        $rejected = array_values(array_diff($fields, $this->editableOnceLive));
        if ($item->wasEverLive() && $rejected !== []) {
            $editable = implode(', ', array_map(fn (string $field) => $field === 'expires_at' ? 'expiry date' : ($field === 'content' ? 'message' : $field), $this->editableOnceLive));

            throw new Refused(
                409,
                'PUBLICATION_PUBLISHED_IMMUTABLE',
                "This {$this->kind} was published, so only these can be changed: {$editable}. Archive it and create a new one for anything else.",
                ['editable' => $this->editableOnceLive, 'rejected' => $rejected],
            );
        }
    }

    /** Checks the schedule as it will be after the change: expiry in the future and after the start. */
    public static function assertSchedule(?Carbon $publishAt, ?Carbon $expiresAt): void
    {
        if ($expiresAt === null) {
            return;
        }
        if ($expiresAt->lte(now())) {
            throw ValidationException::withMessages(['expires_at' => ['The expiry date must be in the future.']]);
        }
        if ($publishAt !== null && $expiresAt->lte($publishAt)) {
            throw ValidationException::withMessages(['expires_at' => ['The expiry date must be after the publish date.']]);
        }
    }

    /**
     * Reduces an audience and its optional targets to the columns that go with it.
     *
     * @return array{user_id: ?int, course_id: ?string}
     */
    public static function targets(string $audience, mixed $userId, mixed $courseId): array
    {
        $needsStudent = $audience === Notice::AUDIENCE_STUDENT;
        $needsCourse = $audience === Notice::AUDIENCE_COURSE;

        if ($needsStudent) {
            if (! $userId || ! User::query()->whereKey($userId)->where('role', 'student')->exists()) {
                throw ValidationException::withMessages(['user_id' => ['Choose an existing student.']]);
            }
        }
        if ($needsCourse) {
            if (! $courseId || ! Course::query()->whereKey($courseId)->exists()) {
                throw ValidationException::withMessages(['course_id' => ['Choose an existing course.']]);
            }
        }

        return [
            'user_id' => $needsStudent ? (int) $userId : null,
            'course_id' => $needsCourse ? (string) $courseId : null,
        ];
    }

    /**
     * @param  callable(Model): void  $apply  mutates the locked item
     */
    private function move(User $actor, string $id, string $to, ?string $reason, callable $apply): Model
    {
        return DB::transaction(function () use ($actor, $id, $to, $reason, $apply) {
            /** @var Model $item */
            $item = $this->class::query()->lockForUpdate()->findOrFail($id);

            if (! $item->canMoveTo($to)) {
                throw new Refused(409, 'INVALID_TRANSITION', "A {$item->status} {$this->kind} cannot be changed to {$to}.", [
                    'status' => $item->status,
                    'allowed' => array_values(array_filter(['published', 'unpublished', 'resolved', 'archived'], fn ($status) => $item->canMoveTo($status))),
                ]);
            }

            $from = (string) $item->status;
            $apply($item);
            $item->save();

            AuditTrail::log(
                "{$this->kind}.{$to}",
                $actor,
                $this->kind,
                $item->id,
                before: ['status' => $from],
                after: ['status' => $item->status, 'phase' => $item->phase(), 'publish_at' => $item->publish_at?->toIso8601String(), 'expires_at' => $item->expires_at?->toIso8601String()],
                reason: $reason,
                context: ['audience' => $item->audience, 'course_id' => $item->course_id, 'cohort_id' => $item->getAttribute('cohort_id'), 'title' => $item->title],
                subject: $item->getAttribute('user_id') ? User::query()->find($item->getAttribute('user_id')) : null,
            );

            return $item;
        });
    }
}
