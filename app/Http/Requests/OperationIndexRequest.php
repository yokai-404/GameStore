<?php

namespace App\Http\Requests;

use App\Models\Operation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OperationIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'type' => ['nullable', Rule::in([
                Operation::TYPE_PURCHASE,
                Operation::TYPE_SALE,
                Operation::TYPE_WITHDRAWAL,
                Operation::TYPE_RENT,
                Operation::TYPE_EXPANSION,
                Operation::TYPE_TRANSFER,
            ])],
            'source' => ['nullable', Rule::in(Operation::SOURCES)],
            'from_day' => ['nullable', 'integer', 'min:1'],
            'to_day' => ['nullable', 'integer', 'min:1'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'order' => ['nullable', Rule::in(['asc', 'desc'])],
        ];
    }
}
