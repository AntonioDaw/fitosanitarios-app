<?php

namespace App\Http\Requests;

class CambioEstadoTerritorioRequest extends ApiWriteRequest
{
    public function rules(): array
    {
        return [
            'motivo' => [$this->routeIs('*.desactivar') ? 'required' : 'sometimes', 'nullable', 'string', 'max:4000',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && trim($value) === '') {
                        $fail('El motivo no puede estar vacío.');
                    }
                }],
        ];
    }
}
