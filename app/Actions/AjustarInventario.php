<?php

namespace App\Actions;

use App\Enums\TipoOperacionInventario as Tipo;
use App\Models\Adquisicion;
use App\Models\LoteInventario;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\PartidaInventario;
use App\Models\Producto;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AjustarInventario
{
    public function __construct(
        private RegistrarMovimientoInventario $registrar,
        private ActualizarIncidenciasInventario $incidencias,
    ) {}

    public function __invoke(Producto $producto, ?LoteInventario $lote, User $actor, Tipo $tipo, array $datos): array
    {
        return DB::transaction(function () use ($producto, $lote, $actor, $tipo, $datos) {
            Producto::whereNotNull('unidad_base')->lockForUpdate()->findOrFail($producto->id);
            $lotes = LoteInventario::where('producto_id', $producto->id)->when($lote, fn ($q) => $q->whereKey($lote->id))
                ->orderBy('id')->lockForUpdate()->pluck('id');
            abort_if($lote && $lotes->isEmpty(), 404);
            $partidas = PartidaInventario::whereIn('lote_id', $lotes)->orderBy('id')->lockForUpdate()->get();
            $version = $lote ? (int) MovimientoInventario::whereIn('partida_id', $partidas->modelKeys())->max('id') : null;
            $saldo = BigDecimal::sum('0.000000', ...$partidas->pluck('cantidad_disponible')->all());
            if ($tipo === Tipo::Ajuste && (int) $datos['saldo_version'] !== $version) {
                $this->conflicto('SALDO_DESACTUALIZADO', 'El lote cambió desde el recuento. Consulta el saldo y confirma el recuento.', [
                    'saldo_version' => $version, 'stock_fisico' => (string) $saldo,
                ]);
            }
            $delta = $tipo === Tipo::Ajuste
                ? BigDecimal::of($datos['existencia_fisica'])->toScale(6)->minus($saldo)
                : BigDecimal::of($datos['cantidad'] ?? $saldo)->toScale(6)->negated();
            if ($saldo->plus($delta)->isNegative() || ($tipo !== Tipo::Ajuste && $delta->isZero())) {
                $this->conflicto('STOCK_FISICO_INSUFICIENTE', 'La baja supera las existencias físicas o el saldo ya está agotado.');
            }

            $resultado = [
                'producto_id' => $producto->id, 'lote_id' => $lote?->id, 'saldo_version' => $version,
                'stock_anterior' => (string) $saldo, 'stock_fisico' => (string) $saldo->plus($delta),
                'cantidad_delta' => (string) $delta, 'operacion_id' => null, 'movimientos' => [],
            ];
            if ($delta->isZero()) {
                return $resultado;
            }

            $operacion = OperacionInventario::create(['tipo' => $tipo, 'actor_id' => $actor->id, 'motivo' => $datos['motivo']]);
            if ($delta->isPositive()) {
                $movimientos = [$this->entrada($operacion, $lote, $delta, $datos)];
            } else {
                $movimientos = [];
                $restante = $delta->negated();
                foreach ($partidas->sortBy(fn ($partida) => [$partida->fecha_fifo->toDateString(), $partida->adquisicion_id ?? 0, $partida->id]) as $partida) {
                    if ($restante->isZero()) {
                        break;
                    }
                    $disponible = BigDecimal::of($partida->cantidad_disponible);
                    if ($disponible->isZero()) {
                        continue;
                    }
                    $cantidad = BigDecimal::min($restante, $disponible);
                    $coste = PartidaInventario::costeSalida($cantidad, $disponible, BigDecimal::of($partida->valor_disponible));
                    $movimientos[] = $this->movimiento($operacion, $partida, $cantidad->negated(), $coste->negated());
                    $restante = $restante->minus($cantidad);
                }
            }
            ($this->incidencias)([$producto->id]);

            return array_replace($resultado, [
                'operacion_id' => $operacion->id, 'actor_id' => $actor->id, 'motivo' => $operacion->motivo,
                'ocurrida_en' => $operacion->refresh()->ocurrida_en->toISOString(),
                'saldo_version' => $lote ? max(array_column($movimientos, 'id')) : null,
                'movimientos' => $movimientos,
            ]);
        }, attempts: 3);
    }

    private function entrada(OperacionInventario $operacion, LoteInventario $lote, BigDecimal $cantidad, array $datos): array
    {
        $adquisicion = null;
        if (isset($datos['adquisicion_id'])) {
            $adquisicion = Adquisicion::where('lote_id', $lote->id)->find($datos['adquisicion_id']);
            if ($adquisicion === null) {
                throw ValidationException::withMessages(['adquisicion_id' => 'La adquisición debe corresponder al lote ajustado.']);
            }
            $valor = $cantidad->multipliedBy($adquisicion->precio_total)->dividedBy($adquisicion->cantidad, 2, RoundingMode::HALF_UP);
        } elseif (isset($datos['coste_unitario'])) {
            $valor = $cantidad->multipliedBy($datos['coste_unitario'])->toScale(2, RoundingMode::HALF_UP);
        } else {
            throw ValidationException::withMessages(['coste_unitario' => 'Indica la adquisición de origen o el coste unitario.']);
        }
        if ($valor->compareTo('999999999999999999.99') > 0) {
            throw ValidationException::withMessages(['existencia_fisica' => 'La valoración supera el máximo admitido.']);
        }
        $partida = $lote->partidas()->create([
            'producto_id' => $lote->producto_id, 'operacion_origen_id' => $operacion->id,
            'adquisicion_id' => $adquisicion?->id, 'moneda' => $adquisicion?->moneda ?? 'EUR',
            'fecha_fifo' => $adquisicion?->fecha_adquisicion?->toDateString() ?? now('Europe/Madrid')->toDateString(),
            'coste_unitario_indicado' => $adquisicion ? null : $datos['coste_unitario'],
            'cantidad_disponible' => '0.000000', 'valor_disponible' => '0.00',
        ]);

        return $this->movimiento($operacion, $partida, $cantidad, $valor);
    }

    private function movimiento(OperacionInventario $operacion, PartidaInventario $partida, BigDecimal $cantidad, BigDecimal $valor): array
    {
        $movimiento = ($this->registrar)($operacion, $partida, (string) $cantidad, (string) $valor);

        return [
            'id' => $movimiento->id, 'partida_id' => $partida->id, 'lote_id' => $partida->lote_id,
            'adquisicion_id' => $partida->adquisicion_id, 'moneda' => $partida->moneda,
            'cantidad_delta' => $movimiento->cantidad_delta, 'valor_delta' => $movimiento->valor_delta,
        ];
    }

    private function conflicto(string $codigo, string $mensaje, array $datos = []): never
    {
        throw new HttpResponseException(response()->json(['message' => $mensaje, 'code' => $codigo] + $datos, 409));
    }
}
