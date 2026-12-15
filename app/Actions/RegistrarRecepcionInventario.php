<?php

namespace App\Actions;

use App\Enums\TipoOperacionInventario;
use App\Models\Adquisicion;
use App\Models\OperacionInventario;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegistrarRecepcionInventario
{
    public function __construct(private ActualizarIncidenciasInventario $incidencias) {}

    /** @return array{adquisicion: Adquisicion, partida_id: int, movimiento_id: int} */
    public function __invoke(array $datos, User $actor, RegistrarMovimientoInventario $registrar): array
    {
        return DB::transaction(function () use ($datos, $actor, $registrar) {
            $producto = Producto::lockForUpdate()->findOrFail($datos['producto_id']);
            if (! $producto->estado || $producto->unidad_base === null) {
                throw ValidationException::withMessages(['producto_id' => 'El producto debe estar activo y tener unidad base.']);
            }

            $proveedor = Proveedor::sharedLock()->findOrFail($datos['proveedor_id']);
            if (! $proveedor->estado) {
                throw ValidationException::withMessages(['proveedor_id' => 'El proveedor debe estar activo.']);
            }

            $lote = $producto->lotesInventario()->where('numero_fabricacion', $datos['numero_lote'])->lockForUpdate()->first();
            $caducidad = $datos['caducidad'] ?? null;
            if ($lote !== null && $caducidad !== null && $caducidad !== $lote->caduca_el?->toDateString()) {
                throw new HttpResponseException(response()->json([
                    'message' => 'La caducidad indicada difiere de la registrada para este lote.',
                    'code' => 'CADUCIDAD_LOTE_INCOMPATIBLE',
                ], 409));
            }
            $lote ??= $producto->lotesInventario()->create([
                'numero_fabricacion' => $datos['numero_lote'], 'caduca_el' => $caducidad,
            ]);

            $operacion = OperacionInventario::create([
                'tipo' => TipoOperacionInventario::Adquisicion, 'actor_id' => $actor->id, 'motivo' => 'Recepción de producto.',
            ]);
            $adquisicion = $lote->adquisiciones()->create([
                'operacion_id' => $operacion->id, 'proveedor_id' => $proveedor->id, 'cantidad' => $datos['cantidad'],
                'precio_total' => $datos['precio_total'], 'moneda' => $datos['moneda'] ?? 'EUR',
                'fecha_adquisicion' => $datos['fecha_adquisicion'], 'observaciones' => $datos['observaciones'] ?? null,
            ]);
            $partida = $lote->partidas()->create([
                'producto_id' => $producto->id, 'adquisicion_id' => $adquisicion->id, 'operacion_origen_id' => $operacion->id,
                'fecha_fifo' => $datos['fecha_adquisicion'], 'moneda' => $adquisicion->moneda,
                'cantidad_disponible' => '0.000000', 'valor_disponible' => '0.00',
            ]);
            $movimiento = $registrar($operacion, $partida, $datos['cantidad'], $datos['precio_total']);
            ($this->incidencias)([$producto->id]);

            return ['adquisicion' => $adquisicion, 'partida_id' => $partida->id, 'movimiento_id' => $movimiento->id];
        }, attempts: 3);
    }
}
