<?php

namespace App\Http\Requests;

use App\Models\Cultivo;
use App\Rules\IntegerInput;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;


class TratamientoRequest extends FormRequest
{
    public function authorize(): bool
    {

        return true;
    }

    public function rules(): array
    {
        $rules = [
            'tipo_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:tipos,id'],
            'descripcion' => ['bail', 'required', 'string', function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 65535) {
                    $fail('La descripción supera el límite de 65535 bytes.');
                }
            }],
            'productos' => ['required', 'array', 'list', 'min:1'],
            'productos.*' => ['array'],
            'productos.*.id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'distinct', 'exists:productos,id'],
            'productos.*.cantidad_por_100_litros' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],

            'cultivos' => ['required', 'array', 'list', 'min:1'],
            'cultivos.*' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'distinct', 'exists:cultivos,id'],
        ];

        if ($this->isMethod('POST')) {
            $rules['estado'] = ['bail', 'sometimes', 'nullable', 'integer', new IntegerInput, Rule::in([0, 1, 2])];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'tipo_id.required' => 'El tipo de cultivo es obligatorio.',
            'tipo_id.exists' => 'El tipo de cultivo seleccionado no es válido.',

            'descripcion.string' => 'La descripción debe ser un texto.',
            'descripcion.required' => 'Descripcion es obligatorio.',

            'productos.required' => 'Debe incluir al menos un producto.',
            'productos.array' => 'El campo productos debe ser una lista.',
            'productos.*.id.required' => 'Cada producto debe tener un ID.',
            'productos.*.id.integer' => 'El ID del producto debe ser un número entero.',
            'productos.*.id.exists' => 'Uno o más productos seleccionados no existen.',
            'productos.*.cantidad_por_100_litros.required' => 'Debe indicar la cantidad por 100 litros para cada producto.',
            'productos.*.cantidad_por_100_litros.numeric' => 'La cantidad debe ser un número.',
            'productos.*.cantidad_por_100_litros.min' => 'La cantidad debe ser mayor a 0.',

            'cultivos.required' => 'Debe seleccionar al menos un cultivo.',
            'cultivos.array' => 'El campo cultivos debe ser una lista.',
            'cultivos.*.exists' => 'Uno o más cultivos seleccionados no existen.',
        ];
    }
    /** Comprueba el tipo de cultivo cuando los identificadores ya están validados. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            $hayCultivosDeOtroTipo = Cultivo::whereIn('id', $data['cultivos'])
                ->where('tipo_id', '!=', $data['tipo_id'])
                ->exists();

            if ($hayCultivosDeOtroTipo) {
                $validator->errors()->add(
                    'cultivos',
                    'Algunos cultivos seleccionados no pertenecen al tipo de cultivo indicado.'
                );
            }
        }];
    }

    protected function failedValidation(Validator $validator)
    {
        $response = response()->json([
            'message' => 'Datos erróneos. Por favor verifica los campos.',
            'errors' => $validator->errors(),
        ], 422);

        throw new ValidationException($validator, $response);
    }
}
