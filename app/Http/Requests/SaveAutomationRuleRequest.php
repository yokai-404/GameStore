<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveAutomationRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'threshold' => ['required', 'integer', 'min:0', 'max:100000'],
            'order_quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'threshold.min' => 'Порог не может быть отрицательным.',
            'order_quantity.min' => 'Количество в заказе должно быть не меньше 1.',
        ];
    }
}
