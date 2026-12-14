<?php

namespace App\Http\Controllers;

use App\Actions\RegistrarAdquisicion;
use App\Http\Requests\AdquisicionLoteRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\UnidadProductoRequest;
use App\Http\Resources\UnidadProductoResource;
use App\Models\UnidadProducto;
use App\Traits\ApiResponser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UnidadProductoController extends Controller
{
    use ApiResponser;
    public function index(PaginationRequest $request)
    {
        $unidad_productosPaginados = UnidadProducto::paginate($request->perPage(), page: $request->pageNumber());
        $unidad_productosResource = UnidadProductoResource::collection($unidad_productosPaginados);

        return $this->paginatedResponse($unidad_productosResource, $unidad_productosPaginados);
    }


    public function show($id)
    {
        $unidad_producto = UnidadProducto::find($id);

        if (!$unidad_producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unidad no encontrada'
            ], 404);
        }

        return response()->json(new UnidadProductoResource($unidad_producto), 200);
    }

    public function store(UnidadProductoRequest $request, RegistrarAdquisicion $registrar)
    {
        $data = $request->validated();
        $unidad_producto = $registrar((int) $data['producto_id'], (int) $data['proveedor_id'], 1);

        return response()->json([
            'status' => 'success',
            'message' => 'Unidad de producto registrada',
            'data' => new UnidadProductoResource($unidad_producto)
        ], 201);
    }
    public function storeLote(AdquisicionLoteRequest $request, RegistrarAdquisicion $registrar)
    {
        $validated = $request->validated();

        try {
            $registrar((int) $validated['producto_id'], (int) $validated['proveedor_id'], (int) $validated['cantidad'], 0);

            return response()->json(['message' => 'Unidades registradas correctamente.'], 201);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al registrar las unidades.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(UnidadProductoRequest $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $unidad_producto = UnidadProducto::lockForUpdate()->find($id);

            if (!$unidad_producto) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Producto no encontrado'
                ], 404);
            }

            $validated = $request->validated();

            $unidad_producto->fill($validated);

            if ($unidad_producto->isClean()) {
                return response()->json([
                    'status' => 'info',
                    'message' => 'No se realizaron cambios.'
                ], 200);
            }

            $unidad_producto->save();
            return response()->json([
                'status' => 'success',
                'data' => new UnidadProductoResource($unidad_producto)
            ], 200);
        }, attempts: 3);
    }

    public function destroy($id)
    {
        $unidad_producto = UnidadProducto::find($id);

        if (!$unidad_producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $unidad_producto->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Producto eliminado correctamente'
        ], 200);
    }

    public function listaUnidadProductos(Request $request)
    {
        $productoId = $request->input('producto_id');

        $query = UnidadProducto::query();

        if ($productoId) {
            $query->where('producto_id', $productoId);
        }

        $unidad_productos = $query->get();

        return UnidadProductoResource::collection($unidad_productos);
    }
}
