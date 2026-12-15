<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Tratamiento */
class TratamientoResource extends JsonResource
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
            'tipo' => new TipoResource($this->whenLoaded('tipo')),
            'descripcion' => $this->descripcion,
            'cultivos' => CultivoTratamientoResource::collection($this->cultivos),
            'productos' => ProductoTratamientoResource::collection($this->productos),
            'created_at'=> $this->created_at->toDateTimeString(),
            'estado' => $this->estado
        ];
    }
}
