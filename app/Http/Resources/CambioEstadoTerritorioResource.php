<?php

namespace App\Http\Resources;

use App\Models\CambioEstadoTerritorio;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CambioEstadoTerritorio */
class CambioEstadoTerritorioResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'accion' => $this->accion,
            'motivo' => $this->motivo,
            'actor' => ['id' => $this->actor_id, 'nombre' => $this->actor->name],
            'ocurrido_en' => $this->ocurrido_en->toIso8601String(),
        ];
    }
}
