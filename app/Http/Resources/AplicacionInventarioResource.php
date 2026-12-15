<?php

namespace App\Http\Resources;

use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AplicacionInventarioResource extends JsonResource
{
    public const RELACIONES = ['parcelas.sectores', 'parcelas.consumos', 'productos', 'operaciones:id,aplicacion_id,tipo,ocurrida_en'];

    public function toArray(Request $request): array
    {
        $agua = BigDecimal::zero()->toScale(6);
        $totales = [];
        $parcelas = $this->parcelas->map(function ($parcela) use (&$agua, &$totales): array {
            $agua = $agua->plus($parcela->litros_agua);
            return [
                'parcela_id' => $parcela->parcela_id, 'cobertura' => $parcela->cobertura->value,
                'litros_agua' => $parcela->litros_agua, 'sectores_ids' => $parcela->sectores->pluck('sector_id')->values(),
                'consumos' => $parcela->consumos->map(function ($consumo) use (&$totales): array {
                    $totales[$consumo->producto_id] = ($totales[$consumo->producto_id] ?? BigDecimal::zero())->plus($consumo->cantidad);
                    return ['producto_id' => $consumo->producto_id, 'cantidad' => $consumo->cantidad];
                })->values(),
            ];
        })->values();

        return [
            'id' => $this->id, 'tratamiento_id' => $this->tratamiento_id, 'version_id' => $this->version_id,
            'autor_id' => $this->autor_id, 'fecha_realizacion' => $this->fecha_realizacion->toDateString(),
            'realizada_en' => $this->realizada_en?->toISOString(), 'registrada_en' => $this->registrada_en->toISOString(),
            'aprobada_en' => $this->operaciones->first(fn ($op) => $op->tipo->value === 'aprobacion')?->ocurrida_en->toISOString(),
            'anulada_en' => $this->operaciones->first(fn ($op) => $op->tipo->value === 'anulacion')?->ocurrida_en->toISOString(),
            'rechazada_en' => $this->rechazada_en?->toISOString(), 'rechazada_por' => $this->rechazada_por,
            'motivo_rechazo' => $this->motivo_rechazo, 'observaciones' => $this->observaciones,
            'estado' => $this->estado_flujo->value, 'litros_totales' => (string) $agua, 'parcelas' => $parcelas,
            'productos' => $this->productos->map(fn ($linea) => [
                'producto_id' => $linea->producto_id, 'nombre' => $linea->nombre_producto,
                'unidad_base' => $linea->unidad_base->value, 'dosis_por_litro' => $linea->dosis_por_litro,
                'cantidad_total' => (string) ($totales[$linea->producto_id] ?? BigDecimal::zero())->toScale(6),
            ])->values(),
        ];
    }
}
