<?php

namespace App\Http\Requests\Admin;

use App\Models\Notice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreNoticeRequest extends FormRequest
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
            'body' => ['required', 'string', 'min:1', 'max:5000'],
            'category' => ['sometimes', Rule::in(Notice::CATEGORIES)],
            'audience' => ['required', Rule::in(Notice::AUDIENCES)],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'course_id' => ['sometimes', 'nullable', 'uuid'],
            'publish_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            // Lifecycle fields are set by the publish, unpublish and archive endpoints only.
            'status' => ['prohibited'],
            'published_at' => ['prohibited'],
            'unpublished_at' => ['prohibited'],
            'created_by' => ['prohibited'],
        ];
    }
}
