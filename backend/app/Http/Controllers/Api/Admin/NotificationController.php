<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** An administrator writes a notification to one account (#7). Broadcasts are announcements. */
class NotificationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'title' => 'required|string|max:150',
            'body' => 'nullable|string|max:2000',
            'link' => ['nullable', 'string', 'max:500', 'regex:' . Notifier::LINK_PATTERN],
        ], [
            'link.regex' => 'The link must be a path inside the application, such as /dashboard.',
        ]);

        $recipient = User::query()->findOrFail($data['user_id']);
        $actor = $request->user();

        $notification = DB::transaction(function () use ($actor, $recipient, $data) {
            $notification = Notifier::create(
                $recipient,
                NotificationType::AdminMessage,
                $data['title'],
                $data['body'] ?? null,
                link: $data['link'] ?? null,
            );
            abort_if($notification === null, 422, 'This account cannot receive notifications.');

            AuditTrail::log(
                'notification.sent',
                $actor,
                'notification',
                $notification->id,
                after: ['recipient_id' => $recipient->id, 'title' => $data['title']],
                subject: $recipient,
            );

            return $notification;
        });

        return response()->json(['data' => NotificationResource::make($notification)->resolve($request)], 201);
    }
}
