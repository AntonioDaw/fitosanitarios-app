<?php

namespace App\Http\Controllers;

use App\Actions\CambiarEstadoTerritorio;
use App\Actions\GestionarPlantacion;
use App\Http\Requests\CambioEstadoTerritorioRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\SectorListRequest;
use App\Http\Requests\SectorRequest;
use App\Http\Requests\TipoFiltroRequest;
use App\Http\Resources\CambioEstadoTerritorioResource;
use App\Http\Resources\SectorResource;
use App\Models\CambioEstadoTerritorio;
use App\Models\Parcela;
use App\Models\Sector;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\DB;

class SectorController extends Controller
{
    use ApiResponser;

    public function index(SectorListRequest $request)
    {
        $query = Sector::paraRecurso();
        $estado = $request->validated('estado', 'activos');
        if ($estado === 'activos') {
            $query->where('activo', true)->whereHas('parcela', fn ($q) => $q->where('activo', true));
        } elseif ($estado === 'inactivos') {
            $query->where(fn ($q) => $q->where('activo', false)
                ->orWhereHas('parcela', fn ($parcela) => $parcela->where('activo', false)));
        }
        $sectoresPaginados = $query->orderBy('id')->paginate($request->perPage(), page: $request->pageNumber());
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
        $sector = DB::transaction(function () use ($request): Sector {
            $parcela = Parcela::whereKey($request->validated('parcela_id'))->lockForUpdate()->firstOrFail();
            abort_unless($parcela->activo, 409, 'La parcela está inactiva.');

            return Sector::create($request->validated());
        }, 3);
        $sector = Sector::paraRecurso()->findOrFail($sector->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Sector creado correctamente.',
            'data' => new SectorResource($sector),
        ], 201);
    }

    public function update(SectorRequest $request, Sector $sector)
    {
        $validated = $request->validated();
        $sector = DB::transaction(function () use ($sector, $validated): Sector {
            $parcelaId = Sector::whereKey($sector->id)->value('parcela_id');
            abort_if($parcelaId === null, 404);
            $parcelas = Parcela::whereKey(array_unique([$parcelaId, $validated['parcela_id']]))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actual = Sector::whereKey($sector->id)->lockForUpdate()->firstOrFail();
            abort_if($actual->parcela_id !== $parcelaId, 409, 'La parcela del sector ha cambiado.');
            abort_if(! $actual->activo || ! ($parcelas[$parcelaId]->activo ?? false)
                || ! ($parcelas[$validated['parcela_id']]->activo ?? false), 409, 'El sector no está disponible.');
            $actual->fill($validated);
            $actual->save();

            return $actual;
        }, 3);
        if ($sector->wasChanged() === false) {
            return response()->json([
                'status' => 'info',
                'message' => 'No hay cambios que actualizar.',
            ], 200);
        }

        $sector = Sector::paraRecurso()->findOrFail($sector->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Sector actualizado correctamente.',
            'data' => new SectorResource($sector),
        ]);
    }

    public function desactivar(CambioEstadoTerritorioRequest $request, int $id, CambiarEstadoTerritorio $action)
    {
        return $this->cambiarEstado($request, $id, $action, false);
    }

    public function reactivar(CambioEstadoTerritorioRequest $request, int $id, CambiarEstadoTerritorio $action)
    {
        return $this->cambiarEstado($request, $id, $action, true);
    }

    private function cambiarEstado(CambioEstadoTerritorioRequest $request, int $id, CambiarEstadoTerritorio $action, bool $activo)
    {
        $resultado = $action->ejecutar('sector', $id, $activo, $request->user('api')->id, $request->validated('motivo'));
        $sector = Sector::paraRecurso()->findOrFail($resultado['entidad']->getKey());

        return response()->json([
            'status' => 'success',
            'message' => $activo ? 'Sector reactivado correctamente.' : 'Sector desactivado correctamente.',
            'data' => new SectorResource($sector),
            'cambio_estado' => new CambioEstadoTerritorioResource($resultado['cambio']),
        ]);
    }

    public function cambiosEstado(PaginationRequest $request, int $id)
    {
        Sector::findOrFail($id);
        $pagina = CambioEstadoTerritorio::with('actor:id,name')->where('sector_id', $id)
            ->orderByDesc('ocurrido_en')->orderByDesc('id')
            ->paginate($request->perPage(), page: $request->pageNumber());

        return $this->paginatedResponse(CambioEstadoTerritorioResource::collection($pagina), $pagina);
    }

    public function desplantar(int $id, GestionarPlantacion $plantacion)
    {
        return response()->json(['status' => 'success', 'data' => $plantacion->desplantar($id)]);
    }

    public function sectoresCultivos(TipoFiltroRequest $request)
    {
        $tipoId = $request->validated('tipo_id');
        $sectores = Sector::paraRecurso()->where('activo', true)->whereHas('parcela', fn ($q) => $q->where('activo', true))->whereHas('cultivos.tipo', function ($query) use ($tipoId) {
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
        $sectores = Sector::paraRecurso()->where('activo', true)->whereHas('parcela', fn ($q) => $q->where('activo', true))->doesntHave('cultivos')->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Sectores sin cultivos obtenidos correctamente.',
            'data' => SectorResource::collection($sectores),
        ]);
    }
}
