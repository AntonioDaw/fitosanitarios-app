<?php

namespace App\Http\Requests;

use App\Enums\ModalidadAnulacion;
use App\Rules\IntegerInput;
use Illuminate\Validation\Rule;

class ResolverAplicacionInventarioRequest extends ApiWriteRequest
{
    public function authorize(): bool
    {
        return $this->user('api')->can('resolve', $this->route('aplicacion'));
    }

    public function rules(): array
    {
        if ($this->routeIs('inventario.aplicaciones.anular')) {
            return ['motivo' => ['required', 'string', 'max:4000'], 'modalidad' => ['required', Rule::enum(ModalidadAnulacion::class)]];
        }

        $id = ['required', 'integer', new IntegerInput, 'min:1'];
        $previsualizacion = $this->routeIs('inventario.aplicaciones.previsualizar-asignaciones');

        return [
            'modo' => ['required', $previsualizacion ? 'in:manual' : 'in:fifo,manual'],
            'propuesta_id' => ['sometimes', 'required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'valoracion_id' => $previsualizacion ? ['prohibited'] : ['sometimes', 'required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'asignaciones' => ['required_if:modo,manual', 'prohibited_unless:modo,manual', 'array', 'list', 'min:1', 'max:2000'],
            'asignaciones.*' => ['array:consumo_id,lote_id,cantidad'],
            'asignaciones.*.consumo_id' => $id,
            'asignaciones.*.lote_id' => $id,
            'asignaciones.*.cantidad' => [
                'required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D', 'not_regex:/^0(?:\.0+)?$/D',
            ],
        ];
    }
}
