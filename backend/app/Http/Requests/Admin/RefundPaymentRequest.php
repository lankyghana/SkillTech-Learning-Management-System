<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class RefundPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    public function rules(): array
    {
        return [
            // Minor units (pesewas), as everywhere else money is entered. The currency is the payment's.
            'amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            // The provider's refund id, when known. A refund is recorded once.
            'provider_reference' => ['nullable', 'string', 'max:100', 'unique:payment_refunds,provider_reference'],
            // A refund never changes the payment itself.
            'currency' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['provider_reference.unique' => 'This provider refund has already been recorded.'];
    }
}
