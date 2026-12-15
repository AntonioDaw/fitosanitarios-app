<?php

namespace App\Actions;

use App\Models\AplicacionInventario;
use App\Models\LoteInventario;
use App\Models\PartidaInventario;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AsignarConsumosInventario
{
    /** Calcula sobre una sola lectura de saldos. En aprobación el llamador ya posee los bloqueos de producto. */
    public function __invoke(AplicacionInventario $aplicacion, ?array $manual = null, bool $bloquear = false): array
    {
        $consumos = $aplicacion->consumos()->with('aplicacionParcela:id,parcela_id')
            ->orderBy('aplicacion_parcela_id')->orderBy('id')->get()->keyBy('id');
        $productos = $consumos->pluck('producto_id')->unique()->sort()->values();
        $hoy = now('Europe/Madrid')->toDateString();
        $lotes = LoteInventario::whereIn('producto_id', $productos)
            ->where(fn ($query) => $query->whereNull('caduca_el')->orWhere('caduca_el', '>=', $hoy));
        if ($bloquear) {
            $lotes = $lotes->orderBy('id')->lockForUpdate()->pluck('id');
        } else {
            $lotes = $lotes->select('id');
        }
        $consulta = PartidaInventario::whereIn('lote_id', $lotes)->where('cantidad_disponible', '>', 0);
        $partidas = $bloquear
            ? $consulta->orderBy('id')->lockForUpdate()->get()->sortBy(fn ($partida) => [
                $partida->fecha_fifo->toDateString(), $partida->adquisicion_id ?? 0, $partida->id,
            ])->values()
            : $consulta->orderBy('fecha_fifo')->orderBy('adquisicion_id')->orderBy('id')->get();
        $porProducto = $partidas->groupBy('producto_id');
        $disponibilidad = $partidas->map(fn ($partida) => [
            $partida->id, $partida->lote_id, $partida->producto_id, $partida->fecha_fifo->toDateString(),
            $partida->adquisicion_id, $partida->moneda, $partida->cantidad_disponible, $partida->valor_disponible,
        ])->all();

        $seleccion = $manual === null ? null : $this->validarSeleccion($consumos, $manual);
        $lineas = [];
        $faltantes = [];
        foreach ($consumos as $consumo) {
            $peticiones = $seleccion[$consumo->id] ?? [0 => BigDecimal::of($consumo->cantidad)];
            foreach ($peticiones as $loteId => $solicitada) {
                $restante = $solicitada;
                foreach ($porProducto->get($consumo->producto_id, []) as $partida) {
                    if ($restante->isZero()) {
                        break;
                    }
                    if (($loteId !== 0 && $loteId !== (int) $partida->lote_id) || BigDecimal::of($partida->cantidad_disponible)->isZero()) {
                        continue;
                    }
                    $saldo = BigDecimal::of($partida->cantidad_disponible);
                    $valor = BigDecimal::of($partida->valor_disponible);
                    $cantidad = BigDecimal::min($saldo, $restante);
                    $coste = $cantidad->isEqualTo($saldo) ? $valor
                        : $valor->multipliedBy($cantidad)->dividedBy($saldo, 2, RoundingMode::HALF_UP);
                    $partida->cantidad_disponible = (string) $saldo->minus($cantidad);
                    $partida->valor_disponible = (string) $valor->minus($coste);
                    $restante = $restante->minus($cantidad);
                    $lineas[] = [
                        'consumo_id' => $consumo->id, 'producto_id' => $consumo->producto_id,
                        'parcela_id' => $consumo->aplicacionParcela->parcela_id, 'lote_id' => $partida->lote_id,
                        'partida_id' => $partida->id, 'adquisicion_id' => $partida->adquisicion_id,
                        'moneda' => $partida->moneda, 'cantidad' => (string) $cantidad, 'coste' => (string) $coste,
                    ];
                }
                if (!$restante->isZero()) {
                    $faltantes[] = [
                        'consumo_id' => $consumo->id, 'producto_id' => $consumo->producto_id, 'lote_id' => $loteId ?: null,
                        'requerida' => (string) $solicitada, 'utilizable' => (string) $solicitada->minus($restante),
                        'faltante' => (string) $restante,
                    ];
                }
            }
        }

        return [
            'propuesta_id' => hash('sha256', json_encode([$aplicacion->id, $hoy, $disponibilidad], JSON_THROW_ON_ERROR)),
            'asignaciones' => $lineas, 'faltantes' => $faltantes,
        ];
    }

    private function validarSeleccion(Collection $consumos, array $entradas): array
    {
        $lotes = LoteInventario::whereKey(array_column($entradas, 'lote_id'))->pluck('producto_id', 'id');
        $seleccion = [];
        foreach ($entradas as $indice => $entrada) {
            $consumo = $consumos->get((int) $entrada['consumo_id']);
            $lote = (int) $entrada['lote_id'];
            if ($consumo === null || (int) $lotes->get($lote) !== (int) $consumo->producto_id || isset($seleccion[$consumo->id][$lote])) {
                throw ValidationException::withMessages(["asignaciones.$indice" => 'Indica un consumo propio y un lote de su producto, sin repetir la pareja.']);
            }
            $seleccion[$consumo->id][$lote] = BigDecimal::of($entrada['cantidad'])->toScale(6);
        }
        foreach ($consumos as $consumo) {
            $pedidas = $seleccion[$consumo->id] ?? [];
            $total = BigDecimal::sum(BigDecimal::zero(), ...array_values($pedidas));
            if (!$total->isEqualTo($consumo->cantidad)) {
                throw ValidationException::withMessages(['asignaciones' => 'Los lotes deben cubrir exactamente la cantidad de cada consumo.']);
            }
            ksort($seleccion[$consumo->id]);
        }

        return $seleccion;
    }
}
