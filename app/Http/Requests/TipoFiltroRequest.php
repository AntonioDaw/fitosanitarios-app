<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class TipoFiltroRequest extends FormRequest
{
    public function validationData(): array
    {
        return ['tipo_id' => $this->route('nombre') ?? $this->route('tipoId') ?? $this->query('tipo_id')];
    }

    public function rules(): array
    {
        return ['tipo_id' => ['required', 'integer', 'min:1']];
    }

    /** Conserva el HTTP 400 del filtro de sectores por tipo. */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'error' => 'El parámetro tipo_id debe ser un entero positivo.',
        ], 400));
    }
}
