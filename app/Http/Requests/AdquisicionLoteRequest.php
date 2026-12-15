<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Foundation\Http\FormRequest;

class AdquisicionLoteRequest extends FormRequest
{
    /** La cantidad representa unidades adquiridas y es independiente de la paginación. */
    public function rules(): array
    {
        return [
            'producto_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:productos,id'],
            'proveedor_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:proveedors,id'],
            'cantidad' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'max:250'],
        ];
    }
}
