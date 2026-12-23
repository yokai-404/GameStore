<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from_day' => ['nullable', 'integer', 'min:1'],
            'to_day' => ['nullable', 'integer', 'min:1'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
        ];
    }
}
