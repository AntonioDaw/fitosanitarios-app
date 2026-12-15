<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\CultivoRequest;
use App\Http\Requests\PlantacionRequest;
use App\Http\Requests\TipoFiltroRequest;
use App\Http\Resources\CultivoResource;
use App\Models\Cultivo;
use App\Models\Sector;
use App\Traits\ApiResponser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class CultivoController extends Controller
{
    use ApiResponser;

    public function index(CatalogListRequest $request)
    {
        $search = $request->validated('search');
        $sortBy = $request->validated('sort_by', 'id');
        $sortDir = $request->validated('sort_dir', 'asc');

        $query = $this->cultivosConDatos();

        if ($search !== null && $search !== '') {
            $query->where('nombre', 'like', "%{$search}%");
        }

        $query->orderBy($sortBy, $sortDir);

        $cultivosPaginados = $query->paginate($request->perPage(), page: $request->pageNumber());

        $cultivosResource = CultivoResource::collection($cultivosPaginados);

        return $this->paginatedResponse($cultivosResource, $cultivosPaginados);
    }

    public function listaCultivos()
    {
        $cultivos = $this->cultivosConDatos()->get();

        return CultivoResource::collection($cultivos);
    }

    public function show($id)
    {
        $cultivo = $this->cultivosConDatos()->find($id);

        if (! $cultivo) {
            return $this->notFound('Cultivo no encontrado');
        }

        return response()->json([
            'status' => 'success',
            'data' => new CultivoResource($cultivo),
        ], 200);
    }

    public function store(CultivoRequest $request)
    {
        $cultivo = Cultivo::create($request->validated());
        $cultivo->load('tipo')->loadExists('sectores');

        return response()->json([
            'status' => 'success',
            'message' => 'Cultivo creado correctamente.',
            'data' => new CultivoResource($cultivo),
        ], 201);
    }

    public function update(CultivoRequest $request, Cultivo $cultivo)
    {
        $validated = $request->validated();

        $cultivo->fill($validated);

        if ($cultivo->isClean()) {
            return response()->json([
                'status' => 'info',
                'message' => 'No hay cambios que actualizar.',
            ], 200);
        }
        if (Gate::denies('update', $cultivo)) {
            return response()->json([
                'message' => 'No se puede modificar un cultivo que ya está plantado en un sector.',
            ], 403);
        }
        $cultivo->save();

        return response()->json([
            'status' => 'success',
            'data' => new CultivoResource($this->cultivosConDatos()->findOrFail($cultivo->getKey())),
        ]);
    }

    public function delete($id)
    {
        // Buscar el cultivo antes de eliminarlo
        $cultivo = Cultivo::find($id);

        // Verificar si el cultivo existe
        if (! $cultivo) {
            return $this->notFound('Cultivo no encontrado.');
        }

        // Eliminar el tipo
        $cultivo->delete();

        // Retornar la respuesta con el tipo eliminado
        return response()->json([
            'status' => 'success',
            'data' => $cultivo,
        ], 200); // 200 OK
    }

    public function plantarSector(PlantacionRequest $request, $cultivoId)
    {
        $cultivo = Cultivo::findOrFail($cultivoId);
        $sector = Sector::findOrFail($request->validated('sector_id'));

        // Verifica si el sector ya tiene cultivo
        if ($sector->cultivos()->exists()) {
            return response()->json(['message' => 'El sector ya tiene un cultivo plantado'], 400);
        }
        if ($cultivo->sectores()->where('sectors.id', $sector->id)->exists()) {
            return response()->json(['message' => 'Este cultivo ya está plantado en ese sector'], 400);
        }

        $cultivo->sectores()->attach($sector->id);

        return response()->json(['message' => 'Cultivo plantado correctamente']);
    }

    public function cultivosTipo(TipoFiltroRequest $request)
    {
        $cultivos = $this->cultivosConDatos()->where('tipo_id', $request->validated('tipo_id'))->get();
        $cultivosResource = CultivoResource::collection($cultivos);

        return response()->json([
            'status' => 'success',
            'message' => 'Cultivos del tipo especificado obtenidos correctamente.',
            'data' => $cultivosResource,
        ], 200);
    }

    private function cultivosConDatos(): Builder
    {
        return Cultivo::with('tipo')->withExists('sectores');
    }
}
