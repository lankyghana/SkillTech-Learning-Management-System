<?php

namespace App\Services\Admin;

use App\Models\Announcement;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Administrator changes to announcements (messages to everyone, all students, all instructors, or
 * one course). There is deliberately no delete: an announcement is unpublished or archived.
 */
final class AnnouncementAdministration
{
    private PublicationLifecycle $lifecycle;

    public function __construct()
    {
        $this->lifecycle = PublicationLifecycle::forAnnouncements();
    }

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): Announcement
    {
        return DB::transaction(function () use ($actor, $data) {
            $targets = PublicationLifecycle::targets($data['audience'], null, $data['course_id'] ?? null);
            $publishAt = isset($data['publish_at']) ? Carbon::parse($data['publish_at']) : null;
            $expiresAt = isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;
            PublicationLifecycle::assertSchedule($publishAt, $expiresAt);

            $announcement = Announcement::query()->create([
                'title' => $data['title'],
                'content' => $data['content'],
                'audience' => $data['audience'],
                'course_id' => $targets['course_id'],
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

            if (array_key_exists('audience', $data) || array_key_exists('course_id', $data)) {
                $audience = $data['audience'] ?? $announcement->audience;
                $changed = $audience !== $announcement->audience;
                $targets = PublicationLifecycle::targets(
                    $audience,
                    null,
                    array_key_exists('course_id', $data) ? $data['course_id'] : ($changed ? null : $announcement->course_id),
                );
                $announcement->audience = $audience;
                $announcement->course_id = $targets['course_id'];
            }

            $announcement->save();

            AuditTrail::log(
                'announcement.updated',
                $actor,
                'announcement',
                $announcement->id,
                before: $before,
                after: $this->snapshot($announcement),
                context: ['fields' => array_keys($data), 'content_changed' => array_key_exists('content', $data)],
            );

            return $announcement;
        });
    }

    public function publish(User $actor, string $id, ?string $reason): Announcement
    {
        return $this->lifecycle->publish($actor, $id, $reason);
    }

    public function unpublish(User $actor, string $id, ?string $reason): Announcement
    {
        return $this->lifecycle->unpublish($actor, $id, $reason);
    }

    public function archive(User $actor, string $id, ?string $reason): Announcement
    {
        return $this->lifecycle->archive($actor, $id, $reason);
    }

    /** @return array<string, mixed> */
    private function snapshot(Announcement $announcement): array
    {
        return [
            'title' => $announcement->title,
            'audience' => $announcement->audience,
            'course_id' => $announcement->course_id,
            'status' => $announcement->status,
            'publish_at' => $announcement->publish_at?->toIso8601String(),
            'expires_at' => $announcement->expires_at?->toIso8601String(),
        ];
    }
}
