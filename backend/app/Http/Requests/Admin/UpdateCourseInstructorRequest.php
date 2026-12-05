<?php

namespace App\Http\Requests\Admin;

use App\Models\CourseInstructor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Change the role or period of an instructor assignment that has not ended (#37). */
class UpdateCourseInstructorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'role' => ['sometimes', Rule::in(CourseInstructor::ROLES)],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:500'],
            // The course and the instructor of an assignment never change: end it and assign again.
            'course_id' => ['prohibited'],
            'instructor_id' => ['prohibited'],
            'assigned_by' => ['prohibited'],
        ];
    }
}
