<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Validation\Rule;

class RecepcionInventarioRequest extends ApiWriteRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['clave_idempotencia' => $this->header('Idempotency-Key')]);
    }

    public function rules(): array
    {
        return [
            'clave_idempotencia' => ['required', 'uuid'],
            'producto_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:productos,id'],
            'proveedor_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:proveedors,id'],
            'numero_lote' => ['required', 'string', 'max:100'],
            'cantidad' => ['bail', 'required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D', 'not_regex:/^0(?:\.0+)?$/D'],
            'precio_total' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,2})?$/D'],
            'moneda' => ['sometimes', 'required', Rule::in(['EUR'])],
            'fecha_adquisicion' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Madrid')->toDateString()],
            'caducidad' => ['nullable', 'date_format:Y-m-d'],
            'observaciones' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
