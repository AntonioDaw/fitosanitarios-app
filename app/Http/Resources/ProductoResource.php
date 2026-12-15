<?php

namespace App\Http\Resources;

use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Producto */
class ProductoResource extends JsonResource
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
            'nombre' => $this->nombre,
            'sustancia_activa' => $this->sustancia_activa,
            'presentacion' => $this->presentacion,
            'unidad_base' => $this->unidad_base?->value,
            'uso' => $this->uso,
            'precio' => $request->user('api')?->role === 'admin' ? $this->precio : null,
            'estado' => $this->estado,
            'cantidad_por_100_litros' => $this->pivot?->getAttribute('cantidad_por_100_litros'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

        ];
    }
}
