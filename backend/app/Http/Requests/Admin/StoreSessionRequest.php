<?php

namespace App\Http\Requests\Admin;

use App\Models\CourseSession;
use Illuminate\Foundation\Http\FormRequest;

class StoreSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'course_id' => ['required', 'uuid'],
            'title' => ['required', 'string', 'min:2', 'max:191'],
            // Plain text. Clients must show it as text, never as markup.
            'description' => ['nullable', 'string', 'max:2000'],
            // https only: the link is opened by students, so no javascript:, data: or plain http.
            'meeting_link' => ['required', 'string', 'max:255', 'url:https'],
            'scheduled_at' => ['required', 'date', 'after:now'],
            'duration_minutes' => ['sometimes', 'integer', 'min:' . CourseSession::MIN_DURATION, 'max:' . CourseSession::MAX_DURATION],
            // A new session is always scheduled; status changes go through an update.
            'status' => ['prohibited'],
        ];
    }
}
