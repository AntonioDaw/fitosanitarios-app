<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\TratamientoRequest;
use App\Http\Resources\TratamientoResource;
use App\Models\Tratamiento;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TratamientoController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request)
    {
        $tratamientosPaginados = Tratamiento::whereDoesntHave('versionesInventario')->with($this->relacionesDeVista())->with('tipo')->orderBy('id')->paginate($request->perPage(), page: $request->pageNumber());
        $tratamientosResource = TratamientoResource::collection($tratamientosPaginados);

        return $this->paginatedResponse($tratamientosResource, $tratamientosPaginados);
    }

    public function show($id)
    {
        $tratamiento = Tratamiento::whereDoesntHave('versionesInventario')->with($this->relacionesDeVista())->with('tipo')->find($id);

        if (! $tratamiento) {
            return $this->notFound('Tratamiento no encontrado');
        }

        return response()->json(new TratamientoResource($tratamiento), 200);
    }

    public function store(TratamientoRequest $request)
    {
        return DB::transaction(function () use ($request) {
            $validated = $request->validated();
            $tratamiento = Tratamiento::create([
                'tipo_id' => $validated['tipo_id'],
                'descripcion' => $validated['descripcion'],
                'estado' => $validated['estado'] ?? 0,
            ]);

            $this->syncRelaciones($tratamiento, $validated);

            return response()->json([
                'message' => 'Tratamiento creado correctamente',
                'tratamiento' => $tratamiento->load('cultivos', 'productos'),
            ], 201);
        }, attempts: 3);
    }

    public function update(TratamientoRequest $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $tratamiento = Tratamiento::whereDoesntHave('versionesInventario')->lockForUpdate()->find($id);

            if (! $tratamiento) {
                return $this->notFound('Tratamiento no encontrado');
            }

            if (Gate::denies('update', $tratamiento)) {
                return response()->json(['error' => 'No se puede modificar un tratamiento que no está pendiente.'], 403);
            }

            $validated = $request->validated();

            $tratamiento->fill($validated);

            $tratamiento->save();

            $this->syncRelaciones($tratamiento, $validated);

            return response()->json([
                'status' => 'success',
                'data' => new TratamientoResource($tratamiento->load($this->relacionesDeVista())),
            ], 200);
        }, attempts: 3);
    }

    public function avanzarEstado($id)
    {
        return DB::transaction(function () use ($id) {
            $tratamiento = Tratamiento::whereDoesntHave('versionesInventario')->lockForUpdate()->findOrFail($id);

            switch ($tratamiento->estado) {
                case 0:
                    $tratamiento->estado = 1;
                    break;
                case 1:
                    $tratamiento->estado = 2;
                    break;
                case 2:
                    return response()->json([
                        'message' => 'El tratamiento ya está terminado y no puede avanzar más.',
                    ], 400);
            }

            $tratamiento->save();

            return response()->json([
                'message' => 'Estado del tratamiento actualizado.',
                'nuevo_estado' => $tratamiento->estado,
            ]);
        }, attempts: 3);
    }

    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            $tratamiento = Tratamiento::whereDoesntHave('versionesInventario')->lockForUpdate()->find($id);

            if (! $tratamiento) {
                return $this->notFound('Tratamiento no encontrado');
            }

            if (Gate::denies('delete', $tratamiento)) {
                return response()->json(['error' => 'No se puede borrar un tratamiento activo, quiza olvidaste finalizarlo.'], 403);
            }

            $tratamiento->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Tratamiento eliminado correctamente',
            ], 200);
        }, attempts: 3);
    }

    /** Sincroniza las dos tablas pivote dentro de la transacción de escritura. */
    private function syncRelaciones(Tratamiento $tratamiento, array $data): void
    {
        $tratamiento->cultivos()->sync($data['cultivos']);

        $productosSyncData = [];
        foreach ($data['productos'] as $producto) {
            $productosSyncData[$producto['id']] = [
                'cantidad_por_100_litros' => $producto['cantidad_por_100_litros'],
            ];
        }
        $tratamiento->productos()->sync($productosSyncData);
    }

    public function tratamientosTipo(CatalogListRequest $request)
    {
        $search = $request->validated('search');
        $sortBy = $request->validated('sort_by', 'id');
        $sortDir = $request->validated('sort_dir', 'asc');

        $query = Tratamiento::whereDoesntHave('versionesInventario')->with($this->relacionesDeVista())->with('tipo')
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
        $tratamientos = Tratamiento::whereDoesntHave('versionesInventario')->with($this->relacionesDeVista())->with('tipo')
            ->where('estado', 1)->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Tratamientos del tipo especificado obtenidos correctamente.',
            'data' => TratamientoResource::collection($tratamientos),
        ], 200);
    }

    /** Carga la receta y sus unidades disponibles o con resto para toda la colección. */
    private function relacionesDeVista(): array
    {
        return [
            'cultivos.sectores',
            'productos.unidad_productos' => fn ($query) => $query->where('estado', '<>', 2)
                ->with(['producto:id,nombre', 'proveedor:id,nombre']),
        ];
    }
}
