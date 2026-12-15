<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;

class RectificarCaducidadRequest extends ApiWriteRequest
{
    public function rules(): array
    {
        return [
            'caduca_el' => ['present', 'nullable', 'date_format:Y-m-d'],
            'caducidad_version' => ['required', 'integer', new IntegerInput, 'min:0'],
            'motivo' => ['required', 'string', 'max:4000'],
        ];
    }
}
