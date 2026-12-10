<?php

namespace App\Http\Requests\Admin;

use App\Models\CourseSession;
use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSessionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return Listing::pagingRules() + [
            // Upcoming (the default): live now, or scheduled and not yet started. Past: everything else.
            'when' => ['sometimes', Rule::in(['upcoming', 'past', 'all'])],
            'course_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in(CourseSession::STATUSES)],
        ];
    }
}
