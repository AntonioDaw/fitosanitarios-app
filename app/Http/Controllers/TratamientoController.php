<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\TratamientoRequest;
use App\Http\Resources\TratamientoResource;
use App\Models\Tratamiento;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\Gate;

class TratamientoController extends Controller
{
    use ApiResponser;
    public function index(PaginationRequest $request)
    {
        $tratamientosPaginados = Tratamiento::with(['productos', 'cultivos', 'tipo'])->orderBy('id')->paginate($request->perPage(), page: $request->pageNumber());
        $tratamientosResource = TratamientoResource::collection($tratamientosPaginados);

        return $this->paginatedResponse($tratamientosResource, $tratamientosPaginados);
    }

    public function show($id)
    {
        $tratamiento = Tratamiento::with(['productos','cultivos', 'tipo'])->find($id);

        if (!$tratamiento) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unidad no encontrada'
            ], 404);
        }

        return response()->json(new TratamientoResource($tratamiento), 200);
    }

    public function store(TratamientoRequest $request)
    {
        $validated = $request->validated();
        $tratamiento = Tratamiento::create([
            'tipo_id' => $validated['tipo_id'],
            'descripcion' => $validated['descripcion'],
            'estado' => $validated['estado'] ?? 0,
        ]);

        $tratamiento->cultivos()->sync($validated['cultivos']);

        $productosSyncData = [];
        foreach ($validated['productos'] as $producto) {
            $productosSyncData[$producto['id']] = [
                'cantidad_por_100_litros' => $producto['cantidad_por_100_litros'],
            ];
        }
        $tratamiento->productos()->sync($productosSyncData);

        return response()->json([
            'message' => 'Tratamiento creado correctamente',
            'tratamiento' => $tratamiento->load('cultivos', 'productos'),
        ], 201);
    }

    // Actualizar producto
    public function update(TratamientoRequest $request, $id)
    {

        $tratamiento= Tratamiento::find($id);

        if (!$tratamiento) {
           return response()->json([
                'status' => 'error',
                'message' => 'Tratamiento no encontrado'
            ], 404);
        }

        if (Gate::denies('update', $tratamiento)) {
            return response()->json(['error' => 'No se puede modificar un tratamiento que no está pendiente.'], 403);
        }


        $validated = $request->validated();

        $tratamiento->fill($validated);

        $tratamiento->save();

        $tratamiento->cultivos()->sync($validated['cultivos']);

        $productosSyncData = [];
        foreach ($validated['productos'] as $producto) {
            $productosSyncData[$producto['id']] = [
                'cantidad_por_100_litros' => $producto['cantidad_por_100_litros'],
            ];
        }
        $tratamiento->productos()->sync($productosSyncData);
        return response()->json([
            'status' => 'success',
            'data' => new TratamientoResource($tratamiento)
        ], 200);
    }

    public function avanzarEstado($id)
    {
        $tratamiento = Tratamiento::findOrFail($id);

        switch ($tratamiento->estado) {
            case 0:
                $tratamiento->estado = 1;
                break;
            case 1:
                $tratamiento->estado = 2;
                break;
            case 2:
                return response()->json([
                    'message' => 'El tratamiento ya está terminado y no puede avanzar más.'
                ], 400);
        }

        $tratamiento->save();

        return response()->json([
            'message' => 'Estado del tratamiento actualizado.',
            'nuevo_estado' => $tratamiento->estado
        ]);
    }

    public function destroy($id)
    {

        $tratamiento = Tratamiento::find($id);

        if (!$tratamiento) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tratamiento no encontrado'
            ], 404);
        }

        if (Gate::denies('delete', $tratamiento)) {
            return response()->json(['error' => 'No se puede borrar un tratamiento activo, quiza olvidaste finalizarlo.'], 403);
        }


        $tratamiento->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Tratamiento eliminado correctamente'
        ], 200);
    }

    public function tratamientosTipo(CatalogListRequest $request)
    {
        $search = $request->validated('search');
        $sortBy = $request->validated('sort_by', 'id');
        $sortDir = $request->validated('sort_dir', 'asc');

        $query = Tratamiento::with(['productos', 'cultivos', 'tipo'])
            ->where('tipo_id', $request->validated('tipo_id'));

        if ($search !== null && $search !== '') {
            $query->where('descripcion', 'like', "%{$search}%");
        }

        $query->orderBy($sortBy, $sortDir);

        $tratamientos = $query->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Tratamientos del tipo especificado obtenidos correctamente.',
            'data' => TratamientoResource::collection($tratamientos),
        ], 200);
    }

    public function tratamientosForm()
    {
        $tratamientos = Tratamiento::with(['productos', 'cultivos', 'tipo'])
            ->where('estado', 1)->get()
        ;




        return response()->json([
            'status' => 'success',
            'message' => 'Tratamientos del tipo especificado obtenidos correctamente.',
            'data' => TratamientoResource::collection($tratamientos),
        ], 200);
    }


}
