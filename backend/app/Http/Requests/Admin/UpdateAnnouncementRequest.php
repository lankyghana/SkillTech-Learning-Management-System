<?php

namespace App\Http\Requests\Admin;

use App\Models\Announcement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:2', 'max:191'],
            'content' => ['sometimes', 'string', 'min:1', 'max:5000'],
            'audience' => ['sometimes', Rule::in(Announcement::AUDIENCES)],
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
