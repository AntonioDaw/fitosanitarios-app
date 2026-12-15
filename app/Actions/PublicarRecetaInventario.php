<?php

namespace App\Actions;

use App\Enums\UnidadBaseInventario;
use App\Models\Producto;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

class PublicarRecetaInventario
{
    /** Se invoca dentro de la transacción que posee el bloqueo del tratamiento. */
    public function __invoke(Tratamiento $tratamiento, User $actor, array $entradas, ?int $versionEsperada = null, ?string $motivo = null): TratamientoVersion
    {
        $actual = $tratamiento->versionesInventario()->latest('numero')->first();
        if ($actual?->id !== $versionEsperada) {
            throw new HttpResponseException(response()->json([
                'message' => 'La receta cambió. Consulta la versión vigente.',
                'code' => 'VERSION_RECETA_CAMBIADA',
            ], 409));
        }

        $productos = Producto::whereKey(array_column($entradas, 'producto_id'))->orderBy('id')->sharedLock()->get()->keyBy('id');
        $lineas = [];
        foreach ($entradas as $indice => $entrada) {
            $producto = $productos->get((int) $entrada['producto_id']);
            if (! $producto?->estado || $producto->unidad_base === null) {
                throw ValidationException::withMessages(["productos.$indice.producto_id" => 'El producto debe estar activo y tener unidad base.']);
            }
            $unidad = $producto->unidad_base === UnidadBaseInventario::Litros ? 'ml/L' : 'g/L';
            if (($entrada['unidad_dosis'] ?? $unidad) !== $unidad) {
                throw ValidationException::withMessages(["productos.$indice.unidad_dosis" => 'La dosis no corresponde a la unidad base del producto.']);
            }
            $lineas[$producto->id] = [
                'producto_id' => $producto->id, 'nombre_producto' => $producto->nombre, 'unidad_base' => $producto->unidad_base,
                'dosis_por_litro' => (string) BigDecimal::of($entrada['dosis_por_litro'])->toScale(6),
            ];
        }
        ksort($lineas);
        $dosis = array_column($lineas, 'dosis_por_litro', 'producto_id');
        // Fuerza el cast decimal uniforme en MySQL y SQLite antes de comparar recetas.
        if ($actual && $actual->productos()->orderBy('producto_id')->pluck('dosis_por_litro', 'producto_id')->all() === $dosis) {
            return $actual;
        }

        $vigencia = now('UTC');
        if ($actual && $vigencia->lte($actual->vigente_desde)) {
            throw new HttpResponseException(response()->json(['message' => 'No se pudo establecer una vigencia posterior.'], 409));
        }
        $version = $tratamiento->versionesInventario()->create([
            'actor_id' => $actor->id, 'numero' => ($actual->numero ?? 0) + 1,
            'vigente_desde' => $vigencia, 'creada_en' => $vigencia, 'motivo' => $motivo,
        ]);
        $version->productos()->createMany(array_values($lineas));

        return $version;
    }
}
