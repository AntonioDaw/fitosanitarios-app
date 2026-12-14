<?php

namespace App\Http\Requests;

use App\Models\Parcela;
use Illuminate\Validation\Rule;

class ParcelaRequest extends ApiWriteRequest
{

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }


    public function rules(): array
    {
        $parcela = $this->route('parcela');
        $parcelaId = $parcela instanceof Parcela ? $parcela->getKey() : null;

        $rules = [
            'nombre' => [
                'required',
                'string',
                'max:255',
                Rule::unique('parcelas', 'nombre')->ignore($parcelaId),
            ],
            'numero_parcela' => [
                'required',
                'integer',
                'min:1',
                'max:999',
                Rule::unique('parcelas', 'numero_parcela')->ignore($parcelaId),
            ],
            'area' => [
                'required',
                'numeric',
                'gt:0',
            ],
        ];

        if ($this->isMethod('POST')) {
            $rules['n_sectores'] = ['sometimes', 'integer', 'between:0,5'];
        }

        return $rules;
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
            'numero_parcela.required' => 'El número de parcela es obligatorio.',
            'numero_parcela.unique' => 'El número de parcela debe ser único.',
            'area.required' => 'El área es obligatoria.',
            'area.numeric' => 'El área debe ser numérica.',
        ];
    }
}
