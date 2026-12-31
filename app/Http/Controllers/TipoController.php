<?php

namespace App\Http\Controllers;

use App\Http\Requests\PaginationRequest;
use App\Http\Requests\TipoRequest;
use App\Http\Resources\TipoResource;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\DB;

class TipoController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request)
    {
        $tiposPaginados = Tipo::paginate($request->perPage(), page: $request->pageNumber());
        $tiposResource = TipoResource::collection($tiposPaginados);

        return $this->paginatedResponse($tiposResource, $tiposPaginados);

    }

    public function show($id)
    {
        $tipo = Tipo::find($id);

        if (! $tipo) {
            return $this->notFound('Tipo no encontrado');
        }

        return response()->json([
            'status' => 'success',
            'data' => new TipoResource($tipo),
        ], 200); // OK
    }

    // Metodo para crear un nuevo Tipo
    public function store(TipoRequest $request)
    {
        $tipo = Tipo::create($request->validated());

        return response()->json([
            'status' => 'success',
            'message' => 'Tipo creado correctamente.',
            'data' => new TipoResource($tipo),
        ], 201);
    }

    public function update(TipoRequest $request, Tipo $tipo)
    {
        $validated = $request->validated();

        $tipo->fill($validated);

        if ($tipo->isClean()) {
            return response()->json([
                'status' => 'info',
                'message' => 'No hay cambios que actualizar.',
            ], 200);
        }

        $tipo->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Tipo actualizado correctamente.',
            'data' => new TipoResource($tipo),
        ]);
    }

    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            $tipo = Tipo::whereKey($id)->lockForUpdate()->first();
            if (! $tipo) {
                return $this->notFound('Tipo no encontrado.');
            }

            // La cascada alcanza ambos extremos del vínculo, incluso si sus tipos ya no coinciden.
            $cultivos = $tipo->cultivos()->orderBy('id')->lockForUpdate()->pluck('id');
            if (DB::table('cultivo_tratamiento')->whereIn('cultivo_id', $cultivos)->exists()
                || Tratamiento::where('tipo_id', $tipo->id)->has('cultivos')->exists()) {
                return response()->json([
                    'code' => 'CULTIVO_VINCULADO_A_TRATAMIENTO',
                    'message' => 'No se puede eliminar el tipo porque se perderían vínculos entre variedades y tratamientos.',
                ], 409);
            }

            $tipo->delete();

            return response()->json([
                'status' => 'success',
                'data' => $tipo,
            ]);
        }, attempts: 3);
    }
}
