<?php

namespace App\Http\Requests;

use App\Rules\IntegerInput;

class AjusteInventarioRequest extends ApiWriteRequest
{
    public function rules(): array
    {
        $decimal = ['string', 'regex:/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D'];

        return match ($this->route()->getName()) {
            'inventario.minimo' => ['stock_minimo' => ['present', 'nullable', ...$decimal]],
            'inventario.ajuste' => [
                'motivo' => ['required', 'string', 'max:4000'],
                'existencia_fisica' => ['required', ...$decimal],
                'saldo_version' => ['required', 'integer', new IntegerInput, 'min:0'],
                'adquisicion_id' => ['sometimes', 'required', 'integer', new IntegerInput, 'min:1', 'prohibits:coste_unitario'],
                'coste_unitario' => ['sometimes', 'required', ...$decimal],
            ],
            'inventario.baja.lote' => [
                'motivo' => ['required', 'string', 'max:4000'],
                'cantidad' => ['sometimes', 'required', ...$decimal, 'not_regex:/^0(?:\.0+)?$/D'],
            ],
            default => ['motivo' => ['required', 'string', 'max:4000']],
        };
    }
}
