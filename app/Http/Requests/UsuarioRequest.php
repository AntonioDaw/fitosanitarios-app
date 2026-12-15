<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Validation\Rule;

class UsuarioRequest extends ApiWriteRequest
{
    protected const VALIDATION_MESSAGE = 'Errores de validación.';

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
            'activo' => ['sometimes', 'boolean'],
        ];
    }
}
