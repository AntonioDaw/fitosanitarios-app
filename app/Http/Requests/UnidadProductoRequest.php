<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class UnidadProductoRequest extends ApiWriteRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'producto_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:productos,id'],
                'proveedor_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:proveedors,id'],
            ];
        }

        return ['estado' => ['bail', 'required', 'integer', new IntegerInput, Rule::in([0, 1, 2])]];
    }

    public function messages(): array
    {
        return [
            'producto_id.required' => 'Debe indicar a qué producto pertenece.',
            'producto_id.exists' => 'El producto seleccionado no es válido.',

            'proveedor_id.required' => 'Debe indicar un proveedor.',
            'proveedor_id.exists' => 'El proveedor seleccionado no es válido.',

            'estado.required' => 'El estado es obligatorio.',
            'estado.in' => 'El estado debe ser valido.',
        ];
    }
}
