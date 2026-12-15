<?php

namespace App\Services\Admin;

use App\Models\Notice;
use App\Models\User;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Administrator changes to notices (messages to one student, a course, or all students). */
final class NoticeAdministration
{
    private PublicationLifecycle $lifecycle;

    public function __construct()
    {
        $this->lifecycle = PublicationLifecycle::forNotices();
    }

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): Notice
    {
        return DB::transaction(function () use ($actor, $data) {
            $targets = PublicationLifecycle::targets($data['audience'], $data['user_id'] ?? null, $data['course_id'] ?? null);
            $publishAt = isset($data['publish_at']) ? Carbon::parse($data['publish_at']) : null;
            $expiresAt = isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;
            PublicationLifecycle::assertSchedule($publishAt, $expiresAt);

            $notice = Notice::query()->create([
                'title' => $data['title'],
                'body' => $data['body'],
                'category' => $data['category'] ?? 'informational',
                'audience' => $data['audience'],
                'status' => Notice::DRAFT,
                'publish_at' => $publishAt,
                'expires_at' => $expiresAt,
                'created_by' => $actor->id,
            ] + $targets);

            AuditTrail::log('notice.created', $actor, 'notice', $notice->id, after: $this->snapshot($notice), subject: $this->recipient($notice));

            return $notice;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $actor, string $id, array $data): Notice
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            /** @var Notice $notice */
            $notice = Notice::query()->lockForUpdate()->findOrFail($id);
            $this->lifecycle->assertEditable($notice, array_keys($data));
            $before = $this->snapshot($notice);

            foreach (['title', 'body', 'category'] as $field) {
                if (array_key_exists($field, $data)) {
                    $notice->{$field} = $data[$field];
                }
            }

            if (array_key_exists('publish_at', $data)) {
                $notice->publish_at = $data['publish_at'] ? Carbon::parse($data['publish_at']) : null;
            }
            if (array_key_exists('expires_at', $data)) {
                $notice->expires_at = $data['expires_at'] ? Carbon::parse($data['expires_at']) : null;
            }
            PublicationLifecycle::assertSchedule($notice->publish_at, $notice->expires_at);

            if (array_key_exists('audience', $data) || array_key_exists('user_id', $data) || array_key_exists('course_id', $data)) {
                $audience = $data['audience'] ?? $notice->audience;
                // Moving to a different audience drops the old target unless a new one was sent.
                $changed = $audience !== $notice->audience;
                $targets = PublicationLifecycle::targets(
                    $audience,
                    array_key_exists('user_id', $data) ? $data['user_id'] : ($changed ? null : $notice->user_id),
                    array_key_exists('course_id', $data) ? $data['course_id'] : ($changed ? null : $notice->course_id),
                );
                $notice->audience = $audience;
                $notice->user_id = $targets['user_id'];
                $notice->course_id = $targets['course_id'];
            }

            $notice->save();

            AuditTrail::log(
                'notice.updated',
                $actor,
                'notice',
                $notice->id,
                before: $before,
                after: $this->snapshot($notice),
                context: ['fields' => array_keys($data), 'body_changed' => array_key_exists('body', $data)],
                subject: $this->recipient($notice),
            );

            return $notice;
        });
    }

    public function publish(User $actor, string $id, ?string $reason): Notice
    {
        return $this->lifecycle->publish($actor, $id, $reason, function (Notice $notice) {
            if ($notice->audience === Notice::AUDIENCE_STUDENT && ! $notice->student?->isStudent()) {
                throw new Refused(422, 'RECIPIENT_NOT_A_STUDENT', 'The recipient is no longer a student account.');
            }
        });
    }

    public function unpublish(User $actor, string $id, ?string $reason): Notice
    {
        return $this->lifecycle->unpublish($actor, $id, $reason);
    }

    public function resolve(User $actor, string $id, ?string $reason): Notice
    {
        return $this->lifecycle->resolve($actor, $id, $reason);
    }

    public function archive(User $actor, string $id, ?string $reason): Notice
    {
        return $this->lifecycle->archive($actor, $id, $reason);
    }

    /** Only a draft that never went out and does not concern payment or the account can be deleted. */
    public function delete(User $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            /** @var Notice $notice */
            $notice = Notice::query()->lockForUpdate()->findOrFail($id);

            if ($notice->isProtected()) {
                throw new Refused(409, 'NOTICE_PROTECTED', 'This notice was published or concerns payment or the account, so it is kept. Archive it instead.', [
                    'reasons' => array_values(array_filter([
                        $notice->wasEverLive() ? 'previously_published' : null,
                        in_array($notice->category, Notice::PROTECTED_CATEGORIES, true) ? 'protected_category' : null,
                    ])),
                    'category' => $notice->category,
                ]);
            }

            $before = $this->snapshot($notice);
            $subject = $this->recipient($notice);
            $notice->delete();

            AuditTrail::log('notice.deleted', $actor, 'notice', $id, before: $before, subject: $subject);
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(Notice $notice): array
    {
        return [
            'title' => $notice->title,
            'category' => $notice->category,
            'audience' => $notice->audience,
            'user_id' => $notice->user_id,
            'course_id' => $notice->course_id,
            'status' => $notice->status,
            'publish_at' => $notice->publish_at?->toIso8601String(),
            'expires_at' => $notice->expires_at?->toIso8601String(),
        ];
    }

    private function recipient(Notice $notice): ?User
    {
        return $notice->user_id ? User::query()->find($notice->user_id) : null;
    }
}
