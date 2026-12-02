<?php

namespace App\Http\Requests\Admin;

use App\Models\Enrollment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            // Pending is reached by settlement, never by an administrator.
            'status' => ['required', Rule::in([
                Enrollment::STATUS_WITHDRAWN, Enrollment::STATUS_ACTIVE, Enrollment::STATUS_COMPLETED,
            ])],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'total_price' => ['prohibited'],
            'amount_paid' => ['prohibited'],
            'balance_due' => ['prohibited'],
            'payment_status' => ['prohibited'],
            'payment_deadline' => ['prohibited'],
            'access_locked' => ['prohibited'],
        ];
    }
}
