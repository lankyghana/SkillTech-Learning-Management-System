<?php

namespace App\Http\Requests\Admin;

use App\Models\CourseSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:191'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'meeting_link' => ['sometimes', 'required', 'string', 'max:255', 'url:https'],
            // That a changed time is in the future is checked against the stored time (SessionAdministration).
            'scheduled_at' => ['sometimes', 'required', 'date'],
            'duration_minutes' => ['sometimes', 'required', 'integer', 'min:' . CourseSession::MIN_DURATION, 'max:' . CourseSession::MAX_DURATION],
            'status' => ['sometimes', 'required', Rule::in(CourseSession::STATUSES)],
            // A session belongs to the course it was made for; schedule a new one instead.
            'course_id' => ['prohibited'],
        ];
    }
}
