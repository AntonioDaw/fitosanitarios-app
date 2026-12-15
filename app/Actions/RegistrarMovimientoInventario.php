<?php

namespace App\Actions;

use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\PartidaInventario;
use App\Models\Producto;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;

class RegistrarMovimientoInventario
{
    /** La acción de negocio abre la transacción y bloquea primero sus productos en orden de ID. */
    public function __invoke(
        OperacionInventario $operacion,
        PartidaInventario $partida,
        string $cantidadDelta,
        string $valorDelta,
        ?int $consumoId = null,
        ?int $movimientoRevertidoId = null,
    ): MovimientoInventario {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('El movimiento requiere una transacción de inventario.');
        }

        Producto::lockForUpdate()->findOrFail($partida->producto_id);
        $saldo = PartidaInventario::lockForUpdate()->findOrFail($partida->id);
        $cantidad = BigDecimal::of($cantidadDelta)->toScale(6);
        $valor = BigDecimal::of($valorDelta)->toScale(2);
        $nuevaCantidad = BigDecimal::of($saldo->cantidad_disponible)->plus($cantidad);
        $nuevoValor = BigDecimal::of($saldo->valor_disponible)->plus($valor);

        if ($cantidad->isZero() || (! $valor->isZero() && $cantidad->getSign() !== $valor->getSign())
            || $nuevaCantidad->isNegative() || $nuevoValor->isNegative()
            || ($nuevaCantidad->isZero() && ! $nuevoValor->isZero())
            || $nuevaCantidad->compareTo('999999999999.999999') > 0
            || $nuevoValor->compareTo('999999999999999999.99') > 0) {
            throw new DomainException('El movimiento no es compatible con los saldos de la partida.');
        }

        $movimiento = $saldo->movimientos()->create([
            'operacion_id' => $operacion->id,
            'producto_id' => $saldo->producto_id,
            'aplicacion_id' => $operacion->aplicacion_id,
            'consumo_id' => $consumoId,
            'movimiento_revertido_id' => $movimientoRevertidoId,
            'cantidad_delta' => (string) $cantidad,
            'valor_delta' => (string) $valor,
        ]);
        if (! $movimiento->exists || ! $saldo->update([
            'cantidad_disponible' => (string) $nuevaCantidad,
            'valor_disponible' => (string) $nuevoValor,
        ])) {
            throw new LogicException('No se pudo persistir el movimiento junto con su saldo.');
        }

        return $movimiento;
    }
}
