<?php

namespace App\Support\Notifications;

use App\Mail\PlatformNotificationMail;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The one way a notification is created, whichever portal it is for (#7).
 *
 * Event code calls send(). create() is for a caller whose whole job is to make the notification
 * and so needs to know that it failed. A recipient whose role is outside the type's audience is
 * skipped, so that (for example) payment wording can never reach an instructor.
 */
final class Notifier
{
    /** An address inside this application: one leading slash, no host, no spaces or backslashes. */
    public const LINK_PATTERN = '#^/(?![/\\\\])[^\s\\\\]*$#';

    /**
     * Raise a notification because something happened. It is stored once the surrounding
     * transaction has committed (never for one that rolls back), and a failure is reported and
     * swallowed: telling someone about a payment or a grade must never undo it.
     *
     * @param  User|iterable<User>  $recipients
     */
    public static function send(
        User|iterable $recipients,
        NotificationType $type,
        string $title,
        ?string $body = null,
        ?Model $subject = null,
        ?string $link = null,
    ): void {
        // A mistake by the calling code, so it is raised at once rather than after the commit.
        self::assertValid($title, $link);

        $recipients = collect($recipients instanceof User ? [$recipients] : $recipients)
            ->unique(fn (User $user) => $user->getKey());

        DB::afterCommit(function () use ($recipients, $type, $title, $body, $subject, $link) {
            foreach ($recipients as $recipient) {
                try {
                    self::create($recipient, $type, $title, $body, $subject, $link);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * Like send(), for events that can come in great numbers about one thing (a class handing in
     * work, a cohort enrolling). While a recipient has an unread notification of this type about
     * the same group, the new event is added to it (its `count` goes up and its words are rewritten
     * by $words) instead of being stored as another one. Once they read it, the next event starts a
     * fresh notification. Aggregated updates are not emailed again.
     *
     * @param  iterable<User>  $recipients
     * @param  Closure(int): array{0: string, 1: ?string}  $words  title and body for a given count
     * @param  array<string, mixed>  $extra  kept with the notification, for example the course it belongs to
     */
    public static function sendGrouped(
        iterable $recipients,
        NotificationType $type,
        Model $group,
        Closure $words,
        ?string $link = null,
        array $extra = [],
    ): void {
        [$title] = $words(1);
        self::assertValid($title, $link);

        $recipients = collect($recipients)->unique(fn (User $user) => $user->getKey());

        DB::afterCommit(function () use ($recipients, $type, $group, $words, $link, $extra) {
            foreach ($recipients as $recipient) {
                try {
                    DB::transaction(function () use ($recipient, $type, $group, $words, $link, $extra) {
                        $open = $recipient->notifications()
                            ->where('type', $type->value)
                            ->whereNull('read_at')
                            ->where('data->subject->id', (string) $group->getKey())
                            ->lockForUpdate()
                            ->first();

                        if ($open === null) {
                            [$title, $body] = $words(1);
                            self::create($recipient, $type, $title, $body, $group, $link, ['count' => 1] + $extra);

                            return;
                        }

                        $count = (int) ($open->data['count'] ?? 1) + 1;
                        [$title, $body] = $words($count);
                        $open->forceFill([
                            'data' => array_merge($open->data, ['title' => $title, 'body' => $body, 'count' => $count]),
                            // Moves it back to the top of the list.
                            'created_at' => now(),
                        ])->save();
                    });
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /** Store one notification now. Null when the recipient's role may not receive this type. */
    public static function create(
        User $recipient,
        NotificationType $type,
        string $title,
        ?string $body = null,
        ?Model $subject = null,
        ?string $link = null,
        array $extra = [],
    ): ?DatabaseNotification {
        self::assertValid($title, $link);

        if (! in_array((string) $recipient->role, $type->audience(), true)) {
            return null;
        }

        $notification = $recipient->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $type->value,
            'data' => [
                'title' => $title,
                'body' => $body,
                'link' => $link,
                'subject' => $subject ? [
                    'type' => Str::snake(class_basename($subject)),
                    'id' => (string) $subject->getKey(),
                ] : null,
            ] + $extra,
        ]);

        self::email($recipient, $title, $body, $link);

        return $notification;
    }

    private static function assertValid(string $title, ?string $link): void
    {
        if (trim($title) === '') {
            throw new InvalidArgumentException('A notification needs a title.');
        }

        if ($link !== null && preg_match(self::LINK_PATTERN, $link) !== 1) {
            throw new InvalidArgumentException('A notification link must be a path inside the application.');
        }
    }

    /** Off unless configured. Queued, and never allowed to affect the stored notification. */
    private static function email(User $recipient, string $title, ?string $body, ?string $link): void
    {
        if (! config('notifications.mail.enabled') || $recipient->isAccountRestricted()) {
            return;
        }

        DB::afterCommit(function () use ($recipient, $title, $body, $link) {
            try {
                // From configuration, never from the request's Host header.
                $base = rtrim((string) config('app.frontend_url'), '/');

                Mail::to($recipient->email)->queue(new PlatformNotificationMail(
                    heading: $title,
                    body: $body,
                    url: $link !== null && $base !== '' ? $base . $link : null,
                ));
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
