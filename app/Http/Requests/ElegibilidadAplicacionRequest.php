<?php

namespace App\Http\Requests;

class ElegibilidadAplicacionRequest extends PaginationRequest
{
    public function rules(): array
    {
        return parent::rules() + AplicacionPendienteRequest::reglasVigencia() + [
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }
}
