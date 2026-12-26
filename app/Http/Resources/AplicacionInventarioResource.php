<?php

namespace App\Http\Resources;

use App\Models\AplicacionInventario;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin AplicacionInventario */
class AplicacionInventarioResource extends JsonResource
{
    public const RELACIONES = ['parcelas.sectores', 'parcelas.consumos', 'productos',
        'operaciones:id,aplicacion_id,tipo,ocurrida_en,actor_id,modalidad,motivo'];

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

                    return ['consumo_id' => $consumo->id, 'producto_id' => $consumo->producto_id, 'cantidad' => $consumo->cantidad];
                })->values(),
                'variedades_por_sector' => $parcela->sectores->map(fn ($sector) => [
                    'sector_id' => $sector->sector_id, 'cultivo_id' => $sector->cultivo_id_registrado,
                    'nombre' => $sector->cultivo_nombre_registrado,
                ])->values(),
            ];
        })->values();

        $aprobacion = $this->operaciones->first(fn ($op) => $op->tipo->value === 'aprobacion');
        $anulacion = $this->operaciones->first(fn ($op) => $op->tipo->value === 'anulacion');
        $datos = [
            'id' => $this->id, 'tratamiento_id' => $this->tratamiento_id, 'version_id' => $this->version_id,
            'autor_id' => $this->autor_id, 'fecha_realizacion' => $this->fecha_realizacion->toDateString(),
            'realizada_en' => $this->realizada_en?->toISOString(), 'registrada_en' => $this->registrada_en->toISOString(),
            'aprobada_en' => $aprobacion?->ocurrida_en->toISOString(), 'aprobada_por' => $aprobacion?->actor_id,
            'anulada_en' => $anulacion?->ocurrida_en->toISOString(), 'anulada_por' => $anulacion?->actor_id,
            'modalidad_anulacion' => $anulacion?->modalidad?->value, 'motivo_anulacion' => $anulacion?->motivo,
            'rechazada_en' => $this->rechazada_en?->toISOString(), 'rechazada_por' => $this->rechazada_por,
            'motivo_rechazo' => $this->motivo_rechazo, 'observaciones' => $this->observaciones,
            'estado' => $this->estado_flujo->value, 'litros_totales' => (string) $agua, 'parcelas' => $parcelas,
            'productos' => $this->productos->map(fn ($linea) => [
                'producto_id' => $linea->producto_id, 'nombre' => $linea->nombre_producto,
                'unidad_base' => $linea->unidad_base->value, 'dosis_por_litro' => $linea->dosis_por_litro,
                'cantidad_total' => (string) ($totales[$linea->producto_id] ?? BigDecimal::zero())->toScale(6),
            ])->values(),
        ];
        if ($request->user('api')->role === 'admin' && $aprobacion?->relationLoaded('movimientos')) {
            $datos += $this->economia($aprobacion->movimientos);
        }

        return $datos;
    }

    /** Los importes se reconstruyen exclusivamente a partir de las salidas inmutables de aprobación. */
    private function economia(Collection $movimientos): array
    {
        $parcelaPorConsumo = [];
        foreach ($this->parcelas as $parcela) {
            foreach ($parcela->consumos as $consumo) {
                $parcelaPorConsumo[$consumo->id] = $parcela->parcela_id;
            }
        }
        $totales = $productos = $porParcela = [];
        $asignaciones = $movimientos->sortBy('id')->map(function ($salida) use ($parcelaPorConsumo, &$totales, &$productos, &$porParcela): array {
            $partida = $salida->partida;
            $parcela = $parcelaPorConsumo[$salida->consumo_id];
            $moneda = $partida->moneda;
            $coste = BigDecimal::of($salida->valor_delta)->negated();
            $totales[$moneda] = ($totales[$moneda] ?? BigDecimal::zero())->plus($coste);
            $productos[$salida->producto_id][$moneda] = ($productos[$salida->producto_id][$moneda] ?? BigDecimal::zero())->plus($coste);
            $porParcela[$parcela][$moneda] = ($porParcela[$parcela][$moneda] ?? BigDecimal::zero())->plus($coste);

            return [
                'movimiento_id' => $salida->id, 'consumo_id' => $salida->consumo_id, 'producto_id' => $salida->producto_id,
                'parcela_id' => $parcela, 'partida_id' => $partida->id, 'lote_id' => $partida->lote_id,
                'adquisicion_id' => $partida->adquisicion_id, 'cantidad' => (string) BigDecimal::of($salida->cantidad_delta)->negated(),
                'moneda' => $moneda, 'coste' => (string) $coste,
            ];
        })->values();
        $importes = fn (array $valores) => collect($valores)
            ->map(fn (BigDecimal $valor, string $moneda) => ['moneda' => $moneda, 'coste' => (string) $valor])->values();
        $agrupar = fn (array $grupos, string $campo) => collect($grupos)
            ->map(fn (array $valores, int $id) => [$campo => $id, 'importes' => $importes($valores)])->values();

        return [
            'asignaciones' => $asignaciones,
            'costes' => ['total' => $importes($totales), 'por_producto' => $agrupar($productos, 'producto_id'),
                'por_parcela' => $agrupar($porParcela, 'parcela_id')],
        ];
    }
}
