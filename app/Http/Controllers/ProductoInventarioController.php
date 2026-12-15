<?php

namespace App\Http\Controllers;

use App\Enums\UnidadBaseInventario;
use App\Http\Requests\ProductoInventarioRequest;
use App\Models\Producto;
use App\Models\TratamientoVersionProducto;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductoInventarioController extends Controller
{
    public function store(ProductoInventarioRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $this->validarPresentacion($datos['presentacion'] ?? null, UnidadBaseInventario::from($datos['unidad_base']));

        return $this->respuesta(Producto::create($datos), 201);
    }

    public function unidad(ProductoInventarioRequest $request, Producto $producto): JsonResponse
    {
        $unidad = UnidadBaseInventario::from($request->validated('unidad_base'));
        $registro = DB::transaction(function () use ($producto, $unidad) {
            $registro = Producto::lockForUpdate()->findOrFail($producto->id);
            if ($registro->unidad_base === $unidad) {
                return $registro;
            }
            if ($registro->stock_minimo !== null || $registro->lotesInventario()->exists()
                || TratamientoVersionProducto::where('producto_id', $registro->id)->exists()
                || ($registro->unidad_base !== null && ($registro->unidad_productos()->exists() || $registro->tratamientos()->exists()))) {
                throw new HttpResponseException(response()->json([
                    'code' => 'UNIDAD_BASE_EN_USO',
                    'message' => 'La unidad está vinculada al inventario, al mínimo o a una receta.',
                ], 409));
            }
            $this->validarPresentacion($registro->presentacion, $unidad);
            $registro->unidad_base = $unidad;
            $registro->saveOrFail();

            return $registro;
        }, attempts: 3);

        return $this->respuesta($registro);
    }

    private function validarPresentacion(?string $presentacion, UnidadBaseInventario $unidad): void
    {
        if ($presentacion !== null && (($presentacion === 'liquido') !== ($unidad === UnidadBaseInventario::Litros))) {
            throw ValidationException::withMessages(['unidad_base' => 'Usa litros para líquidos y kilogramos para presentaciones sólidas.']);
        }
    }

    private function respuesta(Producto $producto, int $codigo = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => [
            'id' => $producto->id, 'nombre' => $producto->nombre, 'presentacion' => $producto->presentacion,
            'unidad_base' => $producto->unidad_base?->value, 'stock_minimo' => $producto->stock_minimo,
        ]], $codigo);
    }
}
