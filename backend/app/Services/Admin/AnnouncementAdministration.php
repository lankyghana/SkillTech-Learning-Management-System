<?php

namespace App\Services\Admin;

use App\Models\Announcement;
use App\Models\Cohort;
use App\Models\User;
use App\Services\AnnouncementDelivery;
use App\Support\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Administrator changes to announcements (messages to everyone, all students, all instructors, one
 * course or one cohort). There is deliberately no delete: an announcement is unpublished or archived.
 * Publishing notifies the audience, editing rewrites those notifications, and unpublishing or
 * archiving takes them back (#40).
 */
final class AnnouncementAdministration
{
    private PublicationLifecycle $lifecycle;

    public function __construct(private readonly AnnouncementDelivery $delivery)
    {
        $this->lifecycle = PublicationLifecycle::forAnnouncements();
    }

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): Announcement
    {
        return DB::transaction(function () use ($actor, $data) {
            $targets = PublicationLifecycle::targets($data['audience'], null, $data['course_id'] ?? null);
            $cohortId = $this->cohortTarget($data['audience'], $data['cohort_id'] ?? null);
            $publishAt = isset($data['publish_at']) ? Carbon::parse($data['publish_at']) : null;
            $expiresAt = isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;
            PublicationLifecycle::assertSchedule($publishAt, $expiresAt);

            $announcement = Announcement::query()->create([
                'title' => $data['title'],
                'content' => $data['content'],
                'audience' => $data['audience'],
                'course_id' => $targets['course_id'],
                'cohort_id' => $cohortId,
                'author_id' => $actor->id,
                'status' => Announcement::DRAFT,
                'publish_at' => $publishAt,
                'expires_at' => $expiresAt,
            ]);

            AuditTrail::log('announcement.created', $actor, 'announcement', $announcement->id, after: $this->snapshot($announcement));

            return $announcement;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $actor, string $id, array $data): Announcement
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            /** @var Announcement $announcement */
            $announcement = Announcement::query()->lockForUpdate()->findOrFail($id);
            $this->lifecycle->assertEditable($announcement, array_keys($data));
            $before = $this->snapshot($announcement);
            // People have read the earlier wording, so the record keeps it.
            $seen = $announcement->wasEverLive();
            $previousContent = $announcement->content;

            foreach (['title', 'content'] as $field) {
                if (array_key_exists($field, $data)) {
                    $announcement->{$field} = $data[$field];
                }
            }
            if (array_key_exists('publish_at', $data)) {
                $announcement->publish_at = $data['publish_at'] ? Carbon::parse($data['publish_at']) : null;
            }
            if (array_key_exists('expires_at', $data)) {
                $announcement->expires_at = $data['expires_at'] ? Carbon::parse($data['expires_at']) : null;
            }
            PublicationLifecycle::assertSchedule($announcement->publish_at, $announcement->expires_at);

            if (array_intersect(['audience', 'course_id', 'cohort_id'], array_keys($data)) !== []) {
                $audience = $data['audience'] ?? $announcement->audience;
                $changed = $audience !== $announcement->audience;
                $targets = PublicationLifecycle::targets(
                    $audience,
                    null,
                    array_key_exists('course_id', $data) ? $data['course_id'] : ($changed ? null : $announcement->course_id),
                );
                // An unchanged cohort is not checked again: it may have been archived since.
                $cohortId = array_key_exists('cohort_id', $data) ? $data['cohort_id'] : ($changed ? null : $announcement->cohort_id);
                if ($audience !== Announcement::AUDIENCE_COHORT || $changed || $cohortId !== $announcement->cohort_id) {
                    $cohortId = $this->cohortTarget($audience, $cohortId);
                }
                $announcement->audience = $audience;
                $announcement->course_id = $targets['course_id'];
                $announcement->cohort_id = $cohortId;
            }

            $announcement->save();

            $rewritten = $seen && $announcement->content !== $previousContent;
            if ($seen) {
                $this->delivery->refresh($announcement);
            }

            AuditTrail::log(
                'announcement.updated',
                $actor,
                'announcement',
                $announcement->id,
                before: $before + ($rewritten ? ['content' => $previousContent] : []),
                after: $this->snapshot($announcement) + ($rewritten ? ['content' => $announcement->content] : []),
                context: ['fields' => array_keys($data), 'content_changed' => array_key_exists('content', $data)],
            );

            return $announcement;
        });
    }

    public function publish(User $actor, string $id, ?string $reason): Announcement
    {
        $announcement = $this->lifecycle->publish($actor, $id, $reason);

        // After the commit: a delivery that fails does not undo the publication, and the
        // scheduled run sends it later. A future-dated announcement is left for that run.
        try {
            $this->delivery->deliver((string) $announcement->id);
        } catch (Throwable $e) {
            report($e);
        }

        return $announcement;
    }

    public function unpublish(User $actor, string $id, ?string $reason): Announcement
    {
        return $this->takeDown(fn () => $this->lifecycle->unpublish($actor, $id, $reason));
    }

    public function archive(User $actor, string $id, ?string $reason): Announcement
    {
        return $this->takeDown(fn () => $this->lifecycle->archive($actor, $id, $reason));
    }

    /** The status change and the removal of the notifications happen together or not at all. */
    private function takeDown(callable $change): Announcement
    {
        return DB::transaction(function () use ($change) {
            $announcement = $change();
            $this->delivery->withdraw($announcement);

            return $announcement;
        });
    }

    /** The cohort that goes with the audience: required for "cohort", empty otherwise. */
    private function cohortTarget(string $audience, mixed $cohortId): ?string
    {
        if ($audience !== Announcement::AUDIENCE_COHORT) {
            return null;
        }

        $usable = $cohortId && Cohort::query()->whereKey($cohortId)->where('status', '<>', Cohort::STATUS_ARCHIVED)->exists();
        if (! $usable) {
            throw ValidationException::withMessages(['cohort_id' => ['Choose a cohort that is not archived.']]);
        }

        return (string) $cohortId;
    }

    /** @return array<string, mixed> */
    private function snapshot(Announcement $announcement): array
    {
        return [
            'title' => $announcement->title,
            'audience' => $announcement->audience,
            'course_id' => $announcement->course_id,
            'cohort_id' => $announcement->cohort_id,
            'status' => $announcement->status,
            'publish_at' => $announcement->publish_at?->toIso8601String(),
            'expires_at' => $announcement->expires_at?->toIso8601String(),
        ];
    }
}
