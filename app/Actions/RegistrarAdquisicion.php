<?php

namespace App\Actions;

use App\Models\Producto;
use App\Models\UnidadProducto;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class RegistrarAdquisicion
{
    /**
     * Serializa el alta individual y por lote usando la fila del producto.
     * Devuelve la primera unidad. Un estado nulo deja que la base aplique su valor predeterminado.
     */
    public function __invoke(int $productoId, int $proveedorId, int $cantidad, ?int $estado = null): UnidadProducto
    {
        if ($cantidad < 1) {
            throw new InvalidArgumentException('La adquisición debe incluir al menos una unidad.');
        }

        return DB::transaction(function () use ($productoId, $proveedorId, $cantidad, $estado) {
            Producto::lockForUpdate()->findOrFail($productoId);
            $prefijo = UnidadProducto::prefijoCodigo($productoId, $proveedorId);
            $correlativo = UnidadProducto::siguienteCorrelativo($prefijo);
            $atributos = ['producto_id' => $productoId, 'proveedor_id' => $proveedorId];

            if ($estado !== null) {
                $atributos['estado'] = $estado;
            }

            $crearUnidad = fn (int $numero) => UnidadProducto::create($atributos + [
                'codigo_interno' => $prefijo.str_pad((string) $numero, 3, '0', STR_PAD_LEFT),
            ]);

            $primera = $crearUnidad($correlativo);
            for ($i = 1; $i < $cantidad; $i++) {
                $crearUnidad($correlativo + $i);
            }

            return $primera;
        }, attempts: 3);
    }
}
