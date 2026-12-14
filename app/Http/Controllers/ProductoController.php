<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\ProductoRequest;
use App\Http\Resources\ProductoResource;
use App\Models\Producto;
use App\Traits\ApiResponser;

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
        $productos =Producto::all();
        return ProductoResource::collection($productos);
    }

    // Ver detalle de un producto
    public function show($id)
    {
        if (!ctype_digit((string) $id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ID inválido'
            ], 400);
        }

        $producto = Producto::find($id);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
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
            'data' => new ProductoResource($producto)
        ], 201);
    }

    // Actualizar producto
    public function update(ProductoRequest $request, $id)
    {
        if (!ctype_digit((string) $id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ID inválido'
            ], 400);
        }
        $producto = Producto::find($id);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $validated = $request->validated();

        $producto->fill($validated);

        if ($producto->isClean()) {
            return response()->json([
                'status' => 'info',
                'message' => 'No se realizaron cambios.'
            ], 200);
        }

        $producto->save();
        return response()->json([
            'status' => 'success',
            'data' => new ProductoResource($producto)
        ], 200);
    }

    // Eliminar producto
    public function destroy($id)
    {
        if (!ctype_digit((string) $id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ID inválido'
            ], 400);
        }

        $producto = Producto::find($id);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $producto->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Producto eliminado correctamente'
        ], 200);
    }
}
