<?php

namespace App\Http\Requests\Admin;

use App\Models\CourseInstructor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Assign an instructor to a course for a period (#37). Account and overlap rules live in the service. */
class StoreCourseInstructorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'instructor_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['sometimes', Rule::in(CourseInstructor::ROLES)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500'],
            // Who assigned and the course come from the request context, never from the body.
            'assigned_by' => ['prohibited'],
            'course_id' => ['prohibited'],
        ];
    }
}
