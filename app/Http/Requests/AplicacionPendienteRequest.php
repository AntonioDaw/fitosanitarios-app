<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Contracts\Validation\Validator;

class AplicacionPendienteRequest extends ApiWriteRequest
{
    public function rules(): array
    {
        $id = ['bail', 'required', 'integer', new IntegerInput, 'min:1'];

        return [
            'tratamiento_id' => $id,
            'fecha_realizacion' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Madrid')->toDateString()],
            'realizada_en' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
            'version_id' => ['sometimes', ...$id],
            'observaciones' => ['nullable', 'string', 'max:4000'],
            'parcelas' => ['required', 'array', 'list', 'min:1'],
            'parcelas.*' => ['array:parcela_id,cobertura,sectores_ids,litros_agua'],
            'parcelas.*.parcela_id' => [...$id, 'distinct'],
            'parcelas.*.cobertura' => ['required', 'in:completa,parcial'],
            'parcelas.*.sectores_ids' => ['required', 'array', 'list', 'min:1'],
            'parcelas.*.sectores_ids.*' => [...$id, 'distinct'],
            'parcelas.*.litros_agua' => [
                'required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D', 'not_regex:/^0(?:\.0+)?$/D',
            ],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [
                'tratamiento_id', 'fecha_realizacion', 'realizada_en', 'version_id', 'observaciones', 'parcelas',
            ]) as $campo) {
                $validator->errors()->add($campo, 'El campo no se admite al registrar una aplicación.');
            }
        }];
    }
}
