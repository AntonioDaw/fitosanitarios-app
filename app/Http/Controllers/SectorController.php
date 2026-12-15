<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaginationRequest;
use App\Http\Requests\SectorRequest;
use App\Http\Requests\TipoFiltroRequest;
use App\Http\Resources\SectorResource;
use App\Models\Sector;
use App\Traits\ApiResponser;

class SectorController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request)
    {
        $sectoresPaginados = Sector::paraRecurso()->paginate($request->perPage(), page: $request->pageNumber());
        $sectoresResource = SectorResource::collection($sectoresPaginados);

        return $this->paginatedResponse($sectoresResource, $sectoresPaginados);
    }

    public function show($id)
    {
        $sector = Sector::paraRecurso()->find($id);

        if (! $sector) {
            return $this->notFound('Sector no encontrado');
        }

        return response()->json([
            'status' => 'success',
            'data' => new SectorResource($sector),
        ], 200); // OK
    }

    public function store(SectorRequest $request)
    {
        $sector = Sector::create($request->validated());
        $sector->load('parcela')->loadExists('cultivos');

        return response()->json([
            'status' => 'success',
            'message' => 'Sector creado correctamente.',
            'data' => new SectorResource($sector),
        ], 201);
    }

    public function update(SectorRequest $request, Sector $sector)
    {
        $validated = $request->validated();
        $sector->fill($validated);
        if ($sector->isClean()) {
            return response()->json([
                'status' => 'info',
                'message' => 'No hay cambios que actualizar.',
            ], 200);
        }

        $sector->save();
        $sector->load('parcela')->loadExists('cultivos');

        return response()->json([
            'status' => 'success',
            'message' => 'Sector actualizado correctamente.',
            'data' => new SectorResource($sector),
        ]);
    }

    public function delete(Sector $sector)
    {
        $sector->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Sector eliminado correctamente.',
        ]);
    }

    public function sectoresCultivos(TipoFiltroRequest $request)
    {
        $tipoId = $request->validated('tipo_id');
        $sectores = Sector::paraRecurso()->whereHas('cultivos.tipo', function ($query) use ($tipoId) {
            $query->where('id', $tipoId);
        })->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Sectores con cultivos del tipo especificado obtenidos correctamente.',
            'data' => SectorResource::collection($sectores),
        ]);
    }

    public function sectoresSinCultivos()
    {
        $sectores = Sector::paraRecurso()->doesntHave('cultivos')->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Sectores sin cultivos obtenidos correctamente.',
            'data' => SectorResource::collection($sectores),
        ]);
    }
}
