<?php

namespace App\Http\Requests;

use App\Models\Tipo;
use Illuminate\Validation\Rule;

class TipoRequest extends ApiWriteRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Determina las validaciones que se aplican a la solicitud.
     *
     * @return array
     */
    public function rules(): array
    {
        $tipo = $this->route('tipo');
        $tipoId = $tipo instanceof Tipo ? $tipo->getKey() : null;

        return [
            'nombre' => ['required', 'string', 'max:255', Rule::unique('tipos', 'nombre')->ignore($tipoId)],
            'icono' => 'required|string|max:255|regex:/^([a-zA-Z0-9\-\_]+)\.png$/',
        ];
    }
    /**
     * Obtiene mensajes personalizados para las validaciones.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.unique' => 'El nombre debe ser único.',
            'icono.regex' => 'El icono debe ser un archivo .png y solo contener letras, números, guiones y guiones bajos.',
        ];
    }
}
