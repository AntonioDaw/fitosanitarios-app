<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;
use Illuminate\Contracts\Validation\Validator;

class AplicacionPendienteRequest extends ApiWriteRequest
{
    public static function reglasVigencia(): array
    {
        return [
            'fecha_realizacion' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Madrid')->toDateString()],
            'realizada_en' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
            'version_id' => ['sometimes', 'bail', 'required', 'integer', new IntegerInput, 'min:1'],
        ];
    }

    public function rules(): array
    {
        $id = ['bail', 'required', 'integer', new IntegerInput, 'min:1'];

        return self::reglasVigencia() + [
            'tratamiento_id' => $id,
            'observaciones' => ['nullable', 'string', 'max:4000'],
            'parcelas' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'parcelas.*' => ['array:parcela_id,cobertura,sectores_ids,litros_agua'],
            'parcelas.*.parcela_id' => [...$id, 'distinct'],
            'parcelas.*.cobertura' => ['required', 'in:completa,parcial'],
            'parcelas.*.sectores_ids' => ['required', 'array', 'list', 'min:1', 'max:250'],
            'parcelas.*.sectores_ids.*' => [...$id, 'distinct'],
            'parcelas.*.litros_agua' => [
                'required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D', 'not_regex:/^0(?:\.0+)?$/D',
            ],
        ] + ($this->routeIs('inventario.aplicaciones.registrar')
            ? ['huella_previsualizacion' => ['sometimes', 'required', 'string', 'regex:/^[0-9a-f]{64}$/D']] : []);
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $parcelas = $this->input('parcelas');
            if (is_array($parcelas) && $validator->errors()->isEmpty()
                && array_sum(array_map('count', array_column($parcelas, 'sectores_ids'))) > 250) {
                $validator->errors()->add('parcelas', 'Una aplicación admite hasta 250 sectores en total.');
            }
            $permitidos = array_filter(array_keys($this->rules()), fn ($campo) => ! str_contains($campo, '.'));
            foreach (array_diff(array_keys($this->all()), $permitidos) as $campo) {
                $validator->errors()->add($campo, 'El campo no se admite al registrar una aplicación.');
            }
        }];
    }
}
