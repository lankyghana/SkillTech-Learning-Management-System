<?php

namespace App\Http\Requests\Admin;

use App\Models\PaymentReview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in([PaymentReview::REVIEWED, PaymentReview::FLAGGED])],
            // A flag without a reason is of no use to the next person.
            'note' => ['required_if:decision,' . PaymentReview::FLAGGED, 'nullable', 'string', 'min:3', 'max:1000'],
            // A review is a note. It cannot carry a change to the payment.
            'status' => ['prohibited'],
            'amount' => ['prohibited'],
            'amount_minor' => ['prohibited'],
            'currency' => ['prohibited'],
            'reference' => ['prohibited'],
            'verified_at' => ['prohibited'],
        ];
    }
}
