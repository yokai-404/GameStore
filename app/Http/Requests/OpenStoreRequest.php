<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OpenStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payer_store_id' => ['required', 'integer', 'exists:stores,id'],
            'name' => ['nullable', 'string', 'max:60'],
        ];
    }
}
