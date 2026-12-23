<?php

namespace App\Http\Requests;

use App\Models\AdaptationLog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdaptationLogIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'kind' => ['nullable', Rule::in([AdaptationLog::KIND_UPDATE, AdaptationLog::KIND_RESET])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
