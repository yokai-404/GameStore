<?php

namespace App\Http\Requests;

use App\Models\AutomationRun;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AutomationRunIndexRequest extends FormRequest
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
            'status' => ['nullable', Rule::in([
                AutomationRun::STATUS_ORDERED,
                AutomationRun::STATUS_SKIPPED_FUNDS,
                AutomationRun::STATUS_FAILED,
            ])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }
}
