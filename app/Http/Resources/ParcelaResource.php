<?php

namespace App\Http\Resources;

use App\Models\Parcela;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Parcela */
class ParcelaResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'numero_parcela' => $this->numero_parcela,
            'area' => $this->area,
            'activo' => (bool) $this->activo,
            'ultimo_cambio_estado' => $this->ultimoCambio ? new CambioEstadoTerritorioResource($this->ultimoCambio) : null,
            'n_sectores' => $this->sectors->count(),
            'sectors' => $this->sectors->map(function ($sector) {
                return [
                    'id' => $sector->id,
                    'numero_sector' => $sector->numero_sector,
                    'esta_plantado' => $sector->cultivos_exists,
                    'activo' => (bool) $sector->activo,
                    'disponible' => (bool) ($this->activo && $sector->activo),
                    'cultivo_actual' => $sector->cultivos->count() === 1 ? $sector->cultivos->map->only(['id', 'nombre'])->first() : null,
                    'cultivo_ambiguo' => $sector->cultivos->count() > 1,
                    'ultimo_cambio_estado' => $sector->ultimoCambio ? new CambioEstadoTerritorioResource($sector->ultimoCambio) : null,
                ];
            }),
        ];
    }
}
