<?php

namespace App\Http\Requests;

use App\Models\Aplicacion;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
use App\Rules\IntegerInput;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AplicacionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user('api');
        $userId = $this->input('user_id');
        $responsable = is_int($userId) || is_string($userId)
            ? filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        return $user !== null && Gate::forUser($user)->allows('create', [
            Aplicacion::class,
            $responsable === false ? null : $responsable,
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:users,id'],
            'tratamiento_id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'exists:tratamientos,id'],
            'litros' => ['required', 'numeric', 'between:0.01,999999.99'],
            'sectors' => ['required', 'array', 'list', 'min:1'],
            'sectors.*' => ['array'],
            'sectors.*.id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'distinct', 'exists:sectors,id'],
            'sectors.*.litros_aplicados' => ['required', 'numeric', 'between:0.01,999999.99'],
            'unidad_productos' => ['required', 'array', 'list', 'min:1'],
            'unidad_productos.*' => ['array'],
            'unidad_productos.*.id' => ['bail', 'required', 'integer', new IntegerInput, 'min:1', 'distinct', 'exists:unidad_productos,id'],
            'unidad_productos.*.estado' => ['bail', 'required', 'integer', new IntegerInput, Rule::in([0, 1, 2])],
        ];
    }

    /** Comprueba los vínculos de inventario después de validar la estructura de la solicitud. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->validated();
            $productos = Tratamiento::findOrFail($data['tratamiento_id'])
                ->productos()->pluck('productos.id');
            $unidades = UnidadProducto::whereKey(array_column($data['unidad_productos'], 'id'))
                ->get(['id', 'producto_id', 'estado'])->keyBy('id');

            foreach ($data['unidad_productos'] as $index => $item) {
                $unidad = $unidades->get($item['id']);
                if ($unidad === null || !$productos->contains($unidad->producto_id)) {
                    $validator->errors()->add(
                        "unidad_productos.$index.id",
                        'La unidad seleccionada no pertenece a un producto del tratamiento.'
                    );
                } elseif ($unidad->estado >= $item['estado']) {
                    $validator->errors()->add(
                        "unidad_productos.$index.estado",
                        "No puedes revertir el estado hacia atras."
                    );
                }
            }
        }];
    }
    public function messages()
    {
        return [
            // USUARIO
            'user_id.required' => 'Debes seleccionar un responsable de la aplicación.',
            'user_id.exists' => 'El responsable seleccionado no es válido.',

            // TRATAMIENTO
            'tratamiento_id.required' => 'Debes indicar qué tratamiento se aplicó.',
            'tratamiento_id.exists' => 'El tratamiento seleccionado no es válido.',

            // LITROS
            'litros.required' => 'Debes indicar la cantidad total de litros aplicados.',
            'litros.numeric' => 'La cantidad de litros debe ser un valor numérico.',
            'litros.between' => 'La cantidad de litros debe estar entre 0.01 y 999999.99.',

            // SECTORES
            'sectors.required' => 'Debes seleccionar al menos un sector donde se aplicó el tratamiento.',
            'sectors.array' => 'El formato de los sectores no es válido.',
            'sectors.min' => 'Debes seleccionar al menos un sector.',
            'sectors.*.id.required' => 'Falta uno de los sectores seleccionados.',
            'sectors.*.id.exists' => 'Uno de los sectores seleccionados no es válido.',
            'sectors.*.litros_aplicados.required' => 'Debes indicar cuántos litros se aplicaron en cada sector.',
            'sectors.*.litros_aplicados.numeric' => 'Los litros aplicados en cada sector deben ser un número.',
            'sectors.*.litros_aplicados.between' => 'Los litros aplicados deben estar entre 0.01 y 999999.99.',

            // UNIDADES DE PRODUCTO
            'unidad_productos.required' => 'Debes añadir al menos una unidad de producto utilizada.',
            'unidad_productos.array' => 'El formato de las unidades de producto no es válido.',
            'unidad_productos.min' => 'Debes incluir al menos una unidad de producto.',
            'unidad_productos.*.id.required' => 'Falta una de las unidades de producto seleccionadas.',
            'unidad_productos.*.id.exists' => 'Una de las unidades de producto no es válida.',
            'unidad_productos.*.estado.required' => 'Debes indicar el estado en que quedó cada unidad de producto.',
            'unidad_productos.*.estado.integer' => 'El estado de cada unidad debe ser un número válido.',
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        // Modificar el mensaje global
        $response = response()->json([
            'message' => 'Datos erróneos. Por favor verifica los campos.',
            'errors' => $validator->errors(),
        ], 422);

        throw new ValidationException($validator, $response);
    }
}
