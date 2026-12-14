<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Foundation\Http\FormRequest;

class PlantacionRequest extends FormRequest
{
    public function rules(): array
    {
        return ['sector_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:sectors,id']];
    }
}
