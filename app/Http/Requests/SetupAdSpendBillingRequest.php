<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetupAdSpendBillingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_method_id' => 'sometimes|nullable|string',
            'customer_uuid' => 'required|uuid',
            'operation_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'currency' => 'required|string|size:3',
            'authorized_amount_cents' => 'required|integer|min:0',
            'daily_budget' => 'required|numeric|min:1|decimal:0,2',
            'days_to_charge' => 'required|integer|min:1|max:7',
            // Lets the server refuse to charge for a campaign that isn't
            // ready to deploy (e.g. auto-generated budget not yet confirmed).
            'campaign_id' => 'required|integer|exists:campaigns,id',
            'strategy_id' => 'sometimes|nullable|integer|exists:strategies,id',
            'creative_fingerprints' => 'sometimes|array',
            'creative_fingerprints.*' => 'required|string|regex:/^[a-f0-9]{64}$/',
        ];
    }
}
