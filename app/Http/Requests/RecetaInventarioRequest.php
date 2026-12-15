<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;

class RecetaInventarioRequest extends ApiWriteRequest
{
    public function rules(): array
    {
        $id = ['bail', 'required', 'integer', new IntegerInput, 'min:1'];

        if ($this->isMethod('PATCH')) {
            return ['descripcion' => ['required', 'string', 'max:4000']];
        }

        $receta = [
            'motivo' => ['nullable', 'string', 'max:4000'],
            'productos' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'productos.*' => ['array:producto_id,dosis_por_litro,unidad_dosis'],
            'productos.*.producto_id' => [...$id, 'distinct', 'exists:productos,id'],
            'productos.*.dosis_por_litro' => [
                'required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D', 'not_regex:/^0(?:\.0+)?$/D',
            ],
            'productos.*.unidad_dosis' => ['sometimes', 'required', 'in:ml/L,g/L'],
        ];

        return $receta + ($this->isMethod('POST') ? [
            'tipo_id' => [...$id, 'exists:tipos,id'],
            'descripcion' => ['required', 'string', 'max:4000'],
            'cultivos' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'cultivos.*' => [...$id, 'distinct', 'exists:cultivos,id'],
        ] : ['version_esperada' => $id]);
    }
}
