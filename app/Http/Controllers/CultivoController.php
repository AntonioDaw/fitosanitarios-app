<?php

namespace App\Http\Controllers;

use App\Actions\GestionarPlantacion;
use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\CultivoRequest;
use App\Http\Requests\PlantacionMultipleRequest;
use App\Http\Requests\PlantacionRequest;
use App\Http\Requests\TipoFiltroRequest;
use App\Http\Resources\CultivoResource;
use App\Models\Cultivo;
use App\Traits\ApiResponser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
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
        $cultivo = DB::transaction(function () use ($id): Cultivo {
            $cultivo = Cultivo::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($cultivo->sectores()->exists()) {
                throw new HttpResponseException(response()->json([
                    'code' => 'CULTIVO_PLANTADO', 'message' => 'Desplanta todos sus sectores antes de eliminar la variedad.',
                ], 409));
            }
            $cultivo->delete();

            return $cultivo;
        }, 3);

        return response()->json([
            'status' => 'success',
            'data' => $cultivo,
        ], 200);
    }

    public function plantarSector(PlantacionRequest $request, int $cultivoId, GestionarPlantacion $plantacion)
    {
        $plantacion->plantarIndividual($cultivoId, (int) $request->validated('sector_id'));

        return response()->json(['message' => 'Cultivo plantado correctamente']);
    }

    public function plantarSectores(PlantacionMultipleRequest $request, int $id, GestionarPlantacion $plantacion)
    {
        $datos = $plantacion->plantar($id, (int) $request->validated('cultivo_id'), $request->validated('sector_ids'));

        return response()->json(['status' => 'success', 'data' => $datos]);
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
