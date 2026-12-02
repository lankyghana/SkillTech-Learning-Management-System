<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class StoreEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'student_id' => ['required', 'integer', 'exists:users,id'],
            'course_id' => ['required', 'uuid', 'exists:courses,id'],
            'payment_deadline' => ['sometimes', 'nullable', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            // Amounts and states come from the course price and the payments, never from the request.
            'total_price' => ['prohibited'],
            'amount_paid' => ['prohibited'],
            'balance_due' => ['prohibited'],
            'payment_status' => ['prohibited'],
            'status' => ['prohibited'],
            'access_locked' => ['prohibited'],
        ];
    }
}
