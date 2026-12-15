<?php

namespace App\Http\Resources;

use App\Enums\UnidadBaseInventario;
use App\Models\TratamientoVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TratamientoVersion */
class RecetaInventarioResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'numero' => $this->numero,
            'vigente_desde' => $this->vigente_desde->toISOString(),
            'creada_en' => $this->creada_en->toISOString(),
            'actor_id' => $this->actor_id,
            'motivo' => $this->motivo,
            'productos' => $this->productos->map(fn ($linea) => [
                'producto_id' => $linea->producto_id, 'nombre' => $linea->nombre_producto,
                'unidad_base' => $linea->unidad_base->value,
                'unidad_dosis' => $linea->unidad_base === UnidadBaseInventario::Litros ? 'ml/L' : 'g/L',
                'dosis_por_litro' => $linea->dosis_por_litro,
            ])->values(),
        ];
    }
}
