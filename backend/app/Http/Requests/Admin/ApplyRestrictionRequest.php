<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\RestrictionAdministration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Restrict one enrolment (`enrollment_id`), or every enrolment a student has (`student_id`). */
class ApplyRestrictionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'enrollment_id' => ['required_without:student_id', 'prohibits:student_id', 'uuid'],
            'student_id' => ['required_without:enrollment_id', 'prohibits:enrollment_id', 'integer', 'min:1'],
            'category' => ['sometimes', Rule::in(RestrictionAdministration::MANUAL_CATEGORIES)],
            // Kept with the record and in the audit log.
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
