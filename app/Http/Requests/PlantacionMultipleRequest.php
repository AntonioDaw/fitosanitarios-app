<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Foundation\Http\FormRequest;

class PlantacionMultipleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'cultivo_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:cultivos,id'],
            'sector_ids' => ['required', 'array', 'between:1,250'],
            'sector_ids.*' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'distinct', 'exists:sectors,id'],
        ];
    }
}
