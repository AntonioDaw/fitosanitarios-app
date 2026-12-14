<?php

namespace App\Http\Requests;

class CultivoRequest extends ApiWriteRequest
{

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
                'nombre' => 'required|string|max:255',
                'tipo_id' => ['bail', 'required', 'integer', 'min:1', 'exists:tipos,id'],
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
            'nombre' => 'required|string|max:255|unique:cultivos,nombre',
            'nombre.unique' => 'El nombre debe ser único.',
            'tipo_id.required' => 'El tipo es obligatorio.',
            'tipo_id.exists' => 'El tipo no existe.',
        ];
    }
}
