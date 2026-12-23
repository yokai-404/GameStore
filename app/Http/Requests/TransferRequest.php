<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'to_store_id' => ['required', 'integer', 'exists:stores,id'],
            // сумма в копейках
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }
}
