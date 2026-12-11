<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddAdSpendCreditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customer_uuid' => 'required|uuid',
            'operation_id' => 'required|uuid',
            'currency' => 'required|string|size:3',
            'amount' => 'required|numeric|min:50|max:10000|decimal:0,2',
        ];
    }
}
