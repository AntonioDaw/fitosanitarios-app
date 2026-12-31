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
        $validated['tipo_id'] = (int) $validated['tipo_id'];

        return DB::transaction(function () use ($cultivo, $validated) {
            // El modelo de ruta puede haber cambiado mientras esperábamos al alta de un tratamiento.
            $actual = Cultivo::whereKey($cultivo->getKey())->lockForUpdate()->firstOrFail();
            $actual->fill($validated);
            if ($actual->isClean()) {
                return response()->json([
                    'status' => 'info',
                    'message' => 'No hay cambios que actualizar.',
                ]);
            }
            if (Gate::denies('update', $actual)) {
                return response()->json([
                    'message' => 'No se puede modificar un cultivo que ya está plantado en un sector.',
                ], 403);
            }
            if ($actual->isDirty('tipo_id')) {
                $this->exigirSinTratamientos($actual, 'No se puede cambiar el tipo de una variedad vinculada a un tratamiento. Puedes modificar su nombre conservando el tipo.');
            }
            $actual->save();

            return response()->json([
                'status' => 'success',
                'data' => new CultivoResource($actual->load('tipo')->loadExists('sectores')),
            ]);
        }, attempts: 3);
    }

    public function delete($id)
    {
        $cultivo = DB::transaction(function () use ($id): Cultivo {
            $cultivo = Cultivo::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($cultivo->sectores()->exists()) {
                throw new HttpResponseException(response()->json([
                    'code' => 'CULTIVO_PLANTADO',
                    'message' => $cultivo->tratamientos()->exists()
                        ? 'La variedad está plantada y vinculada a un tratamiento. Aunque la desplantes, no podrás eliminarla.'
                        : 'Desplanta todos sus sectores antes de eliminar la variedad.',
                ], 409));
            }
            $this->exigirSinTratamientos($cultivo, 'No se puede eliminar esta variedad porque está vinculada a un tratamiento, aunque esté finalizado.');
            $cultivo->delete();

            return $cultivo;
        }, 3);

        return response()->json([
            'status' => 'success',
            'data' => $cultivo,
        ], 200);
    }

    /** Requiere el bloqueo exclusivo de la variedad, compartido en el alta de tratamientos. */
    private function exigirSinTratamientos(Cultivo $cultivo, string $mensaje): void
    {
        if ($cultivo->tratamientos()->exists()) {
            throw new HttpResponseException(response()->json([
                'code' => 'CULTIVO_VINCULADO_A_TRATAMIENTO', 'message' => $mensaje,
            ], 409));
        }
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
