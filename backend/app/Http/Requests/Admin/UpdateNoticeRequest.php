<?php

namespace App\Http\Requests\Admin;

use App\Models\Notice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNoticeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:2', 'max:191'],
            'body' => ['sometimes', 'string', 'min:1', 'max:5000'],
            'category' => ['sometimes', Rule::in(Notice::CATEGORIES)],
            'audience' => ['sometimes', Rule::in(Notice::AUDIENCES)],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'course_id' => ['sometimes', 'nullable', 'uuid'],
            'publish_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['prohibited'],
            'published_at' => ['prohibited'],
            'unpublished_at' => ['prohibited'],
            'created_by' => ['prohibited'],
        ];
    }
}
