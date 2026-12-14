<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UsuarioRequest extends FormRequest
{
    public function rules(): array
    {
        $usuario = $this->route('usuario');
        $email = Rule::unique('users', 'email');

        if ($usuario instanceof User) {
            $email->ignore($usuario);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', $email],
            'password' => [$this->isMethod('POST') ? 'required' : 'nullable', 'string', 'min:6'],
            'role' => ['required', Rule::in(['admin', 'user'])],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException($validator, response()->json([
            'message' => 'Errores de validación.',
            'errors' => $validator->errors(),
        ], 422));
    }
}
