<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SimulateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'days' => ['required', 'integer', 'min:1', 'max:'.(int) config('game.simulation.max_days')],
            'seed' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }
}
