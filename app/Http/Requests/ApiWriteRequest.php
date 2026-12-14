<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

abstract class ApiWriteRequest extends FormRequest
{
    protected const VALIDATION_MESSAGE = 'Datos erróneos. Por favor verifica los campos.';

    /** Conserva el mensaje de cada formulario, también para reglas evaluadas bajo bloqueo. */
    public function validationResponse(array $errors): JsonResponse
    {
        return response()->json(['message' => static::VALIDATION_MESSAGE, 'errors' => $errors], 422);
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException($validator, $this->validationResponse($validator->errors()->toArray()));
    }
}
