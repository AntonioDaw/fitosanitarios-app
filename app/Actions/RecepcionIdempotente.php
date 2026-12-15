<?php

namespace App\Actions;

use App\Models\Adquisicion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class RecepcionIdempotente
{
    public function __construct(
        private RegistrarRecepcionInventario $registrar,
        private RegistrarMovimientoInventario $movimiento,
    ) {}

    /** La clave se reclama antes de bloquear el producto y se confirma junto con la recepción. */
    public function __invoke(User $actor, string $clave, array $entrada): array
    {
        $datos = $entrada + ['moneda' => 'EUR', 'caducidad' => null, 'observaciones' => null];
        $datos['producto_id'] = (int) $datos['producto_id'];
        $datos['proveedor_id'] = (int) $datos['proveedor_id'];
        $datos['cantidad'] = (string) BigDecimal::of($datos['cantidad'])->toScale(6);
        $datos['precio_total'] = (string) BigDecimal::of($datos['precio_total'])->toScale(2);
        ksort($datos);
        $huella = hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));
        $clave = strtolower($clave);

        return DB::transaction(function () use ($actor, $clave, $huella, $datos) {
            $tabla = DB::table('idempotencia_recepciones');
            $tabla->upsert(
                ['actor_id' => $actor->id, 'clave' => $clave, 'huella' => $huella],
                ['actor_id', 'clave'],
                ['clave'],
            );
            $peticion = $tabla->where('actor_id', $actor->id)->where('clave', $clave)->lockForUpdate()->firstOrFail();
            if ($peticion->huella !== $huella) {
                throw new HttpResponseException(response()->json([
                    'code' => 'CLAVE_IDEMPOTENCIA_REUTILIZADA',
                    'message' => 'La clave ya identifica una recepción con otros datos.',
                ], 409));
            }
            if ($peticion->respuesta !== null) {
                return ['datos' => json_decode($peticion->respuesta, true, flags: JSON_THROW_ON_ERROR), 'repetida' => true];
            }

            $resultado = ($this->registrar)($datos, $actor, $this->movimiento);
            $compra = $resultado['adquisicion'];
            $respuesta = [
                'id' => $compra->id, 'operacion_id' => $compra->operacion_id, 'lote_id' => $compra->lote_id,
                'proveedor_id' => $compra->proveedor_id, 'partida_id' => $resultado['partida_id'],
                'movimiento_id' => $resultado['movimiento_id'], 'cantidad' => $compra->cantidad,
                'precio_total' => $compra->precio_total,
                'coste_unitario' => Adquisicion::costeUnitario($compra->precio_total, $compra->cantidad),
                'moneda' => $compra->moneda, 'fecha_adquisicion' => $compra->fecha_adquisicion->toDateString(),
                'observaciones' => $compra->observaciones,
            ];
            $tabla->update(['adquisicion_id' => $compra->id, 'respuesta' => json_encode($respuesta, JSON_THROW_ON_ERROR)]);

            return ['datos' => $respuesta, 'repetida' => false];
        }, attempts: 3);
    }
}
