<?php

namespace App\Http\Resources;

use App\Models\Sector;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Sector */
class SectorResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'numero_sector' => $this->numero_sector,
            'numero_parcela' => $this->parcela->numero_parcela,
            'parcela_nombre' => $this->parcela->nombre,
            'parcela_id' => $this->parcela_id,
            'esta_plantado' => $this->cultivos_exists,
            'activo' => (bool) $this->activo,
            'disponible' => (bool) ($this->activo && $this->parcela->activo),
            'cultivo_actual' => $this->cultivos->count() === 1 ? $this->cultivos->map->only(['id', 'nombre'])->first() : null,
            'cultivo_ambiguo' => $this->cultivos->count() > 1,
            'ultimo_cambio_estado' => $this->ultimoCambio ? new CambioEstadoTerritorioResource($this->ultimoCambio) : null,
        ];
    }
}
