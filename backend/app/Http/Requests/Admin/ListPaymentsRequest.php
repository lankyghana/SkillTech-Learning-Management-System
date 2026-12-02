<?php

namespace App\Http\Requests\Admin;

use App\Models\Payment;
use App\Support\Admin\Listing;
use App\Support\Admin\PaymentQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPaymentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'student_id' => ['sometimes', 'integer', 'min:1'],
            'course_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in(Payment::STATUSES)],
            'method' => ['sometimes', 'string', 'max:40'],
            'currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            'payment_type' => ['sometimes', 'string', 'max:40'],
            'verified' => ['sometimes', Rule::in(['yes', 'no'])],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ] + Listing::pagingRules() + Listing::sortRules(array_keys(PaymentQuery::SORT_COLUMNS));
    }
}
