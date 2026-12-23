<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Закупка или продажа: список позиций. */
class TradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Добавьте хотя бы одну позицию.',
            'items.*.quantity.min' => 'Количество должно быть не меньше 1.',
            'items.*.product_id.exists' => 'Такого товара нет в каталоге.',
        ];
    }

    /** @return array<int, array{product_id:int, quantity:int}> */
    public function lines(): array
    {
        return array_map(
            fn (array $i) => ['product_id' => (int) $i['product_id'], 'quantity' => (int) $i['quantity']],
            $this->validated('items')
        );
    }
}
