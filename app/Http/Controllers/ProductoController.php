<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\ProductoRequest;
use App\Http\Resources\ProductoResource;
use App\Models\Producto;
use App\Traits\ApiResponser;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProductoController extends Controller
{
    use ApiResponser;

    public function index(CatalogListRequest $request)
    {
        $search = $request->validated('search');
        $sortBy = $request->validated('sort_by', 'id');
        $sortDir = $request->validated('sort_dir', 'asc');
        $query = Producto::query();
        if ($search !== null && $search !== '') {
            $query->where('nombre', 'like', "%{$search}%");
        }

        $query->orderBy($sortBy, $sortDir);

        $productosPaginados = $query->paginate($request->perPage(), page: $request->pageNumber());
        $productosResource = ProductoResource::collection($productosPaginados);

        return $this->paginatedResponse($productosResource, $productosPaginados);
    }

    public function listaProductos()
    {
        $productos = Producto::all();

        return ProductoResource::collection($productos);
    }

    // Ver detalle de un producto
    public function show($id)
    {
        if (! ctype_digit((string) $id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ID inválido',
            ], 400);
        }

        $producto = Producto::find($id);

        if (! $producto) {
            return $this->notFound('Producto no encontrado');
        }

        return response()->json(new ProductoResource($producto), 200);
    }

    // Crear producto
    public function store(ProductoRequest $request)
    {

        $producto = Producto::create($request->validated());

        return response()->json([
            'status' => 'success',
            'message' => 'Producto registrado',
            'data' => new ProductoResource($producto),
        ], 201);
    }

    // Actualizar producto
    public function update(ProductoRequest $request, $id): JsonResponse
    {
        if (! ctype_digit((string) $id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ID inválido',
            ], 400);
        }

        return DB::transaction(function () use ($request, $id) {
            // La clasificación y las operaciones de inventario se coordinan en esta misma fila.
            $producto = Producto::lockForUpdate()->find($id);
            if (! $producto) {
                return $this->notFound('Producto no encontrado');
            }

            $producto->fill($request->validated());
            if ($producto->unidad_base !== null && ! $producto->unidad_base->admitePresentacion($producto->presentacion)) {
                return $request->validationResponse([
                    'presentacion' => ['La presentación no coincide con la unidad guardada. Usa litros para líquidos y kilogramos para sólidos.'],
                ]);
            }

            if ($producto->isClean()) {
                return response()->json([
                    'status' => 'info',
                    'message' => 'No se realizaron cambios.',
                ]);
            }

            $producto->save();

            return response()->json([
                'status' => 'success',
                'data' => new ProductoResource($producto),
            ]);
        }, attempts: 3);
    }

    // Eliminar producto
    public function destroy($id): JsonResponse
    {
        if (! ctype_digit((string) $id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ID inválido',
            ], 400);
        }

        try {
            $eliminados = Producto::whereKey($id)->delete();
        } catch (QueryException $error) {
            // MySQL ER_ROW_IS_REFERENCED_2. Otros fallos de integridad también usan 23000.
            if (($error->errorInfo[0] ?? null) !== '23000' || ($error->errorInfo[1] ?? null) !== 1451) {
                throw $error;
            }

            return response()->json([
                'code' => 'PRODUCTO_REFERENCIADO',
                'message' => 'No se puede eliminar el producto porque está vinculado al inventario o a una receta.',
            ], 409);
        }

        if ($eliminados === 0) {
            return $this->notFound('Producto no encontrado');
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Producto eliminado correctamente',
        ], 200);
    }
}
