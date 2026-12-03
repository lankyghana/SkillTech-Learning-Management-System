<?php

namespace App\Http\Requests\Admin;

use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;

/** Filters for the read-only payment reports: outstanding, overdue installments and reconciliation. */
class PaymentReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'course_id' => ['sometimes', 'uuid'],
            'student_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            // Reconciliation: how old a pending payment must be to count as stale.
            'stale_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
        ] + Listing::pagingRules();
    }
}
