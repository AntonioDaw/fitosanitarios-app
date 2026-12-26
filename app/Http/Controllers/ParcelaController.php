<?php

namespace App\Http\Controllers;

use App\Actions\CambiarEstadoTerritorio;
use App\Http\Requests\CambioEstadoTerritorioRequest;
use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\ParcelaRequest;
use App\Http\Resources\CambioEstadoTerritorioResource;
use App\Http\Resources\ParcelaResource;
use App\Models\CambioEstadoTerritorio;
use App\Models\Parcela;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\DB;

class ParcelaController extends Controller
{
    use ApiResponser;

    public function index(CatalogListRequest $request)
    {
        $search = $request->validated('search');
        $sortBy = $request->validated('sort_by', 'id');
        $sortDir = $request->validated('sort_dir', 'asc');

        $query = Parcela::with($this->sectoresConEstado());
        $estado = $request->validated('estado', 'activos');
        if ($estado !== 'todos') {
            $query->where('activo', $estado === 'activos');
        }

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('nombre', 'like', "%{$search}%")
                    ->orWhere('numero_parcela', 'like', "%{$search}%");
                if (is_numeric($search)) {
                    $q->orHas('sectors', '=', (int) $search);
                }
            });
        }

        $query->orderBy($sortBy, $sortDir);
        $parcelasPaginadas = $query->paginate($request->perPage(), page: $request->pageNumber());
        $parcelasResource = ParcelaResource::collection($parcelasPaginadas);

        return $this->paginatedResponse($parcelasResource, $parcelasPaginadas);
    }

    public function show($id)
    {
        $parcela = Parcela::with($this->sectoresConEstado())->find($id);

        if (! $parcela) {
            return $this->notFound('Parcela no encontrado');
        }

        return response()->json([
            'status' => 'success',
            'data' => new ParcelaResource($parcela),
        ], 200); // OK
    }

    // Metodo para crear un nuevo Tipo
    public function store(ParcelaRequest $request)
    {
        $validated = $request->validated();

        $parcela = DB::transaction(function () use ($validated) {
            $parcela = Parcela::create([
                'nombre' => $validated['nombre'],
                'numero_parcela' => $validated['numero_parcela'],
                'area' => $validated['area'],
            ]);

            for ($i = 1; $i <= ($validated['n_sectores'] ?? 0); $i++) {
                $parcela->sectors()->create(['numero_sector' => $i]);
            }

            return $parcela->load($this->sectoresConEstado());
        });

        return response()->json([
            'status' => 'success',
            'data' => new ParcelaResource($parcela), // incluir sectores en la respuesta
        ], 201);
    }

    public function update(ParcelaRequest $request, Parcela $parcela)
    {
        // Validamos los datos a través de ParcelaRequest
        $validated = $request->validated();

        // Actualizamos los campos del parcela con los datos validados
        $parcela->nombre = $validated['nombre'];
        $parcela->numero_parcela = $validated['numero_parcela'];
        $parcela->area = $validated['area'];

        // Guardamos el parcela actualizado en la base de datos
        $parcela->save();

        // Devolvemos el parcela actualizado
        return response()->json([
            'status' => 'success',
            'data' => $parcela,
        ], 200);
    }

    /** El recuento del JSON usa esta misma colección porque la respuesta incluye cada sector. */
    private function sectoresConEstado(): array
    {
        return ['ultimoCambio.actor:id,name', 'sectors' => fn ($query) => $query
            ->with(['cultivos:id,nombre', 'ultimoCambio.actor:id,name'])->withExists('cultivos')];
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
        $resultado = $action->ejecutar('parcela', $id, $activo, $request->user('api')->id, $request->validated('motivo'));
        $parcela = $resultado['entidad']->load($this->sectoresConEstado());

        return response()->json([
            'status' => 'success',
            'data' => new ParcelaResource($parcela),
            'cambio_estado' => new CambioEstadoTerritorioResource($resultado['cambio']),
        ]);
    }

    public function cambiosEstado(PaginationRequest $request, int $id)
    {
        Parcela::findOrFail($id);
        $pagina = CambioEstadoTerritorio::with('actor:id,name')->where('parcela_id', $id)
            ->orderByDesc('ocurrido_en')->orderByDesc('id')
            ->paginate($request->perPage(), page: $request->pageNumber());

        return $this->paginatedResponse(CambioEstadoTerritorioResource::collection($pagina), $pagina);
    }
}
