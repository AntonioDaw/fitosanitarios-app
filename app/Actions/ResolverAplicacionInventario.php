<?php

namespace App\Actions;

use App\Enums\EstadoAplicacionInventario as Estado;
use App\Enums\ModalidadAnulacion;
use App\Enums\TipoOperacionInventario as Operacion;
use App\Models\AplicacionInventario;
use App\Models\PartidaInventario;
use App\Models\Producto;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class ResolverAplicacionInventario
{
    public function __construct(
        private AsignarConsumosInventario $asignar,
        private RegistrarMovimientoInventario $movimiento,
        private ActualizarIncidenciasInventario $incidencias,
    ) {}

    public function propuesta(AplicacionInventario $aplicacion, ?array $manual = null): array
    {
        $this->exigirEstado($aplicacion, Estado::Pendiente);

        $plan = ($this->asignar)($aplicacion, $manual);
        $plan['coste_estimado'] = collect($plan['asignaciones'])->groupBy('moneda')
            ->map(fn ($lineas, string $moneda) => [
                'moneda' => $moneda, 'coste' => (string) BigDecimal::sum('0.00', ...$lineas->pluck('coste')->all()),
            ])->values();

        if ($manual !== null) {
            $plan['costes'] = $this->costes($plan['asignaciones']);
            $plan['valoracion_id'] = $this->valoracionId($plan);
        }

        return $plan;
    }

    public function aprobar(AplicacionInventario $aplicacion, User $actor, array $datos): AplicacionInventario
    {
        return $this->transaccion(function () use ($aplicacion, $actor, $datos) {
            $registro = $this->bloquear($aplicacion, Estado::Pendiente);
            $plan = ($this->asignar)($registro, $datos['asignaciones'] ?? null, bloquear: true);

            if (isset($datos['propuesta_id']) && $datos['propuesta_id'] !== $plan['propuesta_id']) {
                $this->conflicto('PROPUESTA_DESACTUALIZADA', 'Las existencias cambiaron. Consulta una propuesta nueva.');
            }
            if (isset($datos['valoracion_id']) && $datos['valoracion_id'] !== $this->valoracionId($plan)) {
                $this->conflicto('VALORACION_DESACTUALIZADA', 'La valoración revisada cambió. Consulta una previsualización nueva.');
            }
            if ($plan['faltantes'] !== []) {
                $this->conflicto('STOCK_INSUFICIENTE', 'No hay existencias utilizables suficientes.', ['faltantes' => $plan['faltantes']]);
            }
            if ($plan['asignaciones'] === []) {
                $this->conflicto('APLICACION_SIN_CONSUMOS', 'La aplicación no tiene consumos calculados.');
            }

            $operacion = $registro->operaciones()->create([
                'tipo' => Operacion::Aprobacion, 'actor_id' => $actor->id, 'motivo' => 'Aprobación de aplicación.',
            ]);
            $partidas = PartidaInventario::whereKey(array_column($plan['asignaciones'], 'partida_id'))->get()->keyBy('id');
            foreach ($plan['asignaciones'] as $linea) {
                ($this->movimiento)($operacion, $partidas->get($linea['partida_id']),
                    (string) BigDecimal::of($linea['cantidad'])->negated(),
                    (string) BigDecimal::of($linea['coste'])->negated(), $linea['consumo_id']);
            }
            $registro->updateOrFail(['estado_flujo' => Estado::Aprobada]);
            ($this->incidencias)($registro->productos()->pluck('producto_id')->all());

            return $registro;
        });
    }

    public function anular(AplicacionInventario $aplicacion, User $actor, array $datos): AplicacionInventario
    {
        return $this->transaccion(function () use ($aplicacion, $actor, $datos) {
            $registro = $this->bloquear($aplicacion, Estado::Aprobada);
            $aprobacion = $registro->operaciones()->where('tipo', Operacion::Aprobacion)->first();
            if ($aprobacion === null) {
                $this->conflicto('APROBACION_SIN_HISTORIAL', 'No hay una aprobación trazable que se pueda anular.');
            }
            $modalidad = ModalidadAnulacion::from($datos['modalidad']);
            $operacion = $registro->operaciones()->create([
                'tipo' => Operacion::Anulacion, 'actor_id' => $actor->id,
                'modalidad' => $modalidad, 'motivo' => $datos['motivo'],
            ]);
            if ($modalidad === ModalidadAnulacion::ConReintegro) {
                $salidas = $aprobacion->movimientos()->orderBy('id')->get();
                $partidas = PartidaInventario::whereKey($salidas->pluck('partida_id')->all())
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($salidas as $salida) {
                    ($this->movimiento)($operacion, $partidas->get($salida->partida_id),
                        (string) BigDecimal::of($salida->cantidad_delta)->negated(),
                        (string) BigDecimal::of($salida->valor_delta)->negated(), $salida->consumo_id, $salida->id);
                }
            }
            $registro->updateOrFail(['estado_flujo' => Estado::Anulada]);
            ($this->incidencias)($registro->productos()->pluck('producto_id')->all());

            return $registro;
        });
    }

    private function bloquear(AplicacionInventario $aplicacion, Estado $esperado): AplicacionInventario
    {
        $registro = AplicacionInventario::lockForUpdate()->findOrFail($aplicacion->id);
        $this->exigirEstado($registro, $esperado);
        Producto::whereKey($registro->productos()->pluck('producto_id')->all())->orderBy('id')->lockForUpdate()->get(['id']);

        return $registro;
    }

    private function exigirEstado(AplicacionInventario $aplicacion, Estado $estado): void
    {
        if ($aplicacion->estado_flujo !== $estado) {
            $this->conflicto('ESTADO_APLICACION_INCOMPATIBLE', 'El estado de la aplicación no permite esta operación.');
        }
    }

    private function transaccion(callable $resolver): AplicacionInventario
    {
        try {
            return DB::transaction($resolver, attempts: 3);
        } catch (QueryException $error) {
            if (DB::getDriverName() === 'mysql' && in_array((int) ($error->errorInfo[1] ?? 0), [1205, 1213], true)) {
                $this->conflicto('INVENTARIO_OCUPADO', 'El inventario está ocupado. Actualiza la propuesta y vuelve a intentar la operación.');
            }

            throw $error;
        }
    }

    /** La huella incluye disponibilidad, selección y valoración exactas, sin redondear importes. */
    private function valoracionId(array $plan): string
    {
        return hash('sha256', json_encode([$plan['propuesta_id'], $plan['asignaciones'], $plan['faltantes']], JSON_THROW_ON_ERROR));
    }

    private function costes(array $asignaciones): array
    {
        $totales = $productos = $parcelas = [];
        foreach ($asignaciones as $linea) {
            $moneda = $linea['moneda'];
            $coste = BigDecimal::of($linea['coste']);
            $totales[$moneda] = ($totales[$moneda] ?? BigDecimal::zero())->plus($coste);
            $productos[$linea['producto_id']][$moneda] = ($productos[$linea['producto_id']][$moneda] ?? BigDecimal::zero())->plus($coste);
            $parcelas[$linea['parcela_id']][$moneda] = ($parcelas[$linea['parcela_id']][$moneda] ?? BigDecimal::zero())->plus($coste);
        }
        $importes = fn (array $valores) => collect($valores)
            ->map(fn (BigDecimal $valor, string $moneda) => ['moneda' => $moneda, 'coste' => (string) $valor])->values();
        $agrupar = fn (array $grupos, string $campo) => collect($grupos)
            ->map(fn (array $valores, int $id) => [$campo => $id, 'importes' => $importes($valores)])->values();

        return ['total' => $importes($totales), 'por_producto' => $agrupar($productos, 'producto_id'),
            'por_parcela' => $agrupar($parcelas, 'parcela_id')];
    }

    private function conflicto(string $codigo, string $mensaje, array $datos = []): never
    {
        throw new HttpResponseException(response()->json(['message' => $mensaje, 'code' => $codigo] + $datos, 409));
    }
}
