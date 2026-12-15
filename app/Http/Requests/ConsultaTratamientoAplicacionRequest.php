<?php

namespace App\Http\Requests;

class ConsultaTratamientoAplicacionRequest extends PaginationRequest
{
    public function rules(): array
    {
        return parent::rules() + match ($this->route()->getName()) {
            'inventario.tratamientos' => [
                'tipo_id' => ['sometimes', 'integer', 'min:1'],
                'estado' => ['sometimes', 'in:0,1,2'],
                'search' => ['nullable', 'string', 'max:255'],
            ],
            'inventario.aplicaciones' => [
                'estado' => ['sometimes', 'in:pendiente,aprobada,rechazada,anulada'],
                'tratamiento_id' => ['sometimes', 'integer', 'min:1'],
                'fecha_realizacion' => ['sometimes', 'date_format:Y-m-d'],
            ],
            default => [],
        };
    }
}
