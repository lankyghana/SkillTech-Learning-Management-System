<?php

namespace App\Http\Requests\Admin;

use App\Models\Announcement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:191'],
            // Plain text. Clients must show it as text, never as markup.
            'content' => ['required', 'string', 'min:1', 'max:5000'],
            'audience' => ['required', Rule::in(Announcement::AUDIENCES)],
            'course_id' => ['sometimes', 'nullable', 'uuid'],
            'cohort_id' => ['sometimes', 'nullable', 'uuid'],
            'publish_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['prohibited'],
            'published_at' => ['prohibited'],
            'unpublished_at' => ['prohibited'],
            'author_id' => ['prohibited'],
            'notified_at' => ['prohibited'],
        ];
    }
}
