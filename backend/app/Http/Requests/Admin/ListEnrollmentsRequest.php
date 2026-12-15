<?php

namespace App\Http\Requests\Admin;

use App\Models\Enrollment;
use App\Support\Admin\Listing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListEnrollmentsRequest extends FormRequest
{
    public const SORTS = ['enrolled_at', 'student', 'course', 'status', 'balance_due', 'amount_paid', 'total_price'];

    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'course_id' => ['sometimes', 'uuid'],
            'student_id' => ['sometimes', 'integer', 'min:1'],
            // A cohort's id, or "none" for enrolments that are in no cohort (#34).
            'cohort_id' => ['sometimes', 'string', Rule::when($this->query('cohort_id') !== 'none', ['uuid'])],
            'status' => ['sometimes', Rule::in(Enrollment::STATUS)],
            'payment_status' => ['sometimes', Rule::in(['pending', 'paid', 'failed'])],
            'balance' => ['sometimes', Rule::in(['outstanding', 'settled'])],
            'access' => ['sometimes', Rule::in(['overdue', 'restricted'])],
            // Enrolments with an installment past its due date and grace period (#46).
            'installments' => ['sometimes', Rule::in(['overdue'])],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ] + Listing::pagingRules() + Listing::sortRules(self::SORTS);
    }
}
