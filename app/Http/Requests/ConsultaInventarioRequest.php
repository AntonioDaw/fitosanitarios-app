<?php

namespace App\Http\Requests;

use App\Enums\TipoOperacionInventario;
use Illuminate\Validation\Rule;

class ConsultaInventarioRequest extends PaginationRequest
{
    public function rules(): array
    {
        $columns = match ($this->route()->getName()) {
            'inventario.productos' => ['id', 'nombre', 'stock_fisico', 'stock_actual_utilizable', 'consumo_pendiente', 'stock_tras_aprobacion'],
            'inventario.lotes' => ['id', 'numero_lote', 'caducidad', 'stock_fisico', 'stock_actual_utilizable'],
            'inventario.partidas' => ['id', 'fecha_fifo', 'cantidad_disponible'],
            'inventario.adquisiciones' => ['id', 'fecha_adquisicion', 'cantidad', 'precio_total'],
            'inventario.movimientos' => ['id', 'ocurrida_en', 'cantidad_delta', 'valor_delta'],
            default => throw new \LogicException('Falta configurar la ordenación de inventario.'),
        };

        return parent::rules() + [
            'search' => ['nullable', 'string', 'max:255'],
            'sort_by' => ['sometimes', Rule::in($columns)],
            'sort_dir' => ['sometimes', 'in:asc,desc'],
        ] + match ($this->route()->getName()) {
            'inventario.productos' => [
                'producto_id' => ['sometimes', 'integer', 'min:1'],
                'estado' => ['sometimes', 'in:deficit_proyectado,bajo_minimo_actual,bajo_minimo_proyectado,ok,sin_minimo'],
            ],
            'inventario.lotes' => ['caducado' => ['sometimes', 'boolean']],
            'inventario.partidas' => [],
            'inventario.adquisiciones', 'inventario.movimientos' => [
                'producto_id' => ['sometimes', 'integer', 'min:1'],
                'lote_id' => ['sometimes', 'integer', 'min:1'],
                'desde' => ['sometimes', 'date_format:Y-m-d'],
                'hasta' => [
                    'sometimes', 'date_format:Y-m-d',
                    Rule::when($this->query('desde') !== null, 'after_or_equal:desde'),
                ],
            ] + ($this->routeIs('inventario.movimientos')
                ? ['tipo' => ['sometimes', Rule::enum(TipoOperacionInventario::class)]]
                : ['proveedor_id' => ['sometimes', 'integer', 'min:1']]),
            default => [],
        };
    }
}
