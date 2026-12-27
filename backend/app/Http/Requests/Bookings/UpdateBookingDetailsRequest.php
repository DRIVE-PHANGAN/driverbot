<?php

namespace App\Http\Requests\Bookings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBookingDetailsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'expected_details_version' => ['required', 'integer', 'min:1'],
            'contact_name' => ['sometimes', 'required', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:80'],
            'contact_telegram' => ['nullable', 'string', 'max:80'],
            'payments' => ['sometimes', 'required', 'array:prepayment,deposit'],
            'passport_held_as_deposit' => ['sometimes', 'required', 'boolean'],
            'incident_amount_thb' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
            'incident_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'delivery_start_fee_thb' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'delivery_finish_fee_thb' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
        ];
        foreach (['prepayment', 'deposit'] as $payment) {
            $rules["payments.{$payment}"] = ['required_with:payments', 'array:amount,currency,received'];
            $rules["payments.{$payment}.amount"] = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000', "required_if:payments.{$payment}.received,true"];
            $rules["payments.{$payment}.currency"] = ['required_with:payments', Rule::in(['THB', 'USD'])];
            $rules["payments.{$payment}.received"] = ['required_with:payments', 'boolean'];
        }

        return $rules;
    }
}
