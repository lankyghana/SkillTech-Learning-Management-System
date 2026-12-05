<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** End an instructor assignment now (#37). The reason is optional but recorded. */
class EndCourseInstructorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500']];
    }
}
