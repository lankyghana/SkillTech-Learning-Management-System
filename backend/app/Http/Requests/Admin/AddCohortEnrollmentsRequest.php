<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AddCohortEnrollmentsRequest extends FormRequest
{
    /** The most that can be added in one request. */
    public const MAX = 100;

    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'enrollment_ids' => ['required', 'array', 'min:1', 'max:' . self::MAX],
            'enrollment_ids.*' => ['required', 'uuid', 'distinct'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
