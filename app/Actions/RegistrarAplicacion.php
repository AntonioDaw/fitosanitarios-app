<?php

namespace App\Actions;

use App\Models\Aplicacion;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegistrarAplicacion
{
    /**
     * Registra el gasto, los vínculos y el avance de inventario en una sola transacción.
     * Devuelve null si faltan unidades de algún producto del tratamiento.
     */
    public function __invoke(array $data): ?Aplicacion
    {
        return DB::transaction(function () use ($data) {
            $tratamiento = Tratamiento::whereDoesntHave('versionesInventario')->sharedLock()->findOrFail($data['tratamiento_id']);
            $productos = $tratamiento->productos()->sharedLock()->get();
            $tratamiento->setRelation('productos', $productos);
            $productoIds = array_map('intval', $productos->modelKeys());

            $estados = [];
            foreach ($data['unidad_productos'] as $item) {
                $estados[(int) $item['id']] = (int) $item['estado'];
            }
            $unidadIds = array_keys($estados);
            $unidades = UnidadProducto::whereKey($unidadIds)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $errors = [];

            foreach ($data['unidad_productos'] as $index => $item) {
                $unidad = $unidades->get((int) $item['id']);
                if ($unidad === null || ! in_array((int) $unidad->producto_id, $productoIds, true)) {
                    $errors["unidad_productos.$index.id"] = 'La unidad seleccionada no pertenece a un producto del tratamiento.';
                } elseif ($unidad->estado >= $item['estado']) {
                    $errors["unidad_productos.$index.estado"] = 'No puedes revertir el estado hacia atras.';
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            if (array_diff($productoIds, $unidades->pluck('producto_id')->all()) !== []) {
                return null;
            }

            $aplicacion = Aplicacion::create([
                'user_id' => $data['user_id'],
                'tratamiento_id' => $data['tratamiento_id'],
                'litros' => $data['litros'],
            ]);
            $aplicacion->setRelation('tratamiento', $tratamiento);
            $aplicacion->gasto_por_producto = collect($aplicacion->calcularGastoPorProducto())
                ->map(fn ($item, $productoId) => [
                    'producto_id' => (int) $productoId,
                    'nombre' => $item['nombre'],
                    'cantidad' => round($item['cantidad_total'], 2),
                ])->values()->all();
            $aplicacion->save();

            $sectores = collect($data['sectors'])->mapWithKeys(fn ($item) => [
                $item['id'] => ['litros_aplicados' => $item['litros_aplicados']],
            ]);
            $aplicacion->sectores()->sync($sectores);
            $aplicacion->unidadesProducto()->sync($unidadIds);

            foreach ($unidades as $unidad) {
                $unidad->estado = $estados[$unidad->id];
                $unidad->save();
            }

            return $aplicacion;
        }, attempts: 3);
    }
}
