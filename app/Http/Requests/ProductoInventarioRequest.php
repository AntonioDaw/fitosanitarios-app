<?php

namespace App\Http\Requests;

use App\Enums\UnidadBaseInventario;
use Illuminate\Validation\Rule;

class ProductoInventarioRequest extends ProductoRequest
{
    public function rules(): array
    {
        $unidad = ['unidad_base' => ['required', Rule::enum(UnidadBaseInventario::class)]];

        if (! $this->isMethod('POST')) {
            return $unidad;
        }

        return array_replace(parent::rules(), [
            'precio' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D'],
        ]) + $unidad;
    }
}
