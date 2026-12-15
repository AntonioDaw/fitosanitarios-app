<?php

namespace App\Http\Controllers;

use App\Http\Requests\CatalogListRequest;
use App\Http\Requests\ParcelaRequest;
use App\Http\Resources\ParcelaResource;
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

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('nombre', 'like', "%{$search}%")
                    ->orWhere('numero_parcela', 'like', "%{$search}%");
            });

            if (is_numeric($search)) {
                $query->orHas('sectors', '=', (int) $search);
            }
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
        return ['sectors' => fn ($query) => $query->withExists('cultivos')];
    }

    public function delete($id)
    {
        // Buscar la parcela antes de eliminarla
        $parcela = Parcela::find($id);

        // Verificar si la parcela existe
        if (! $parcela) {
            return $this->notFound('Parcela no encontrada.');
        }

        // Eliminar la parcela
        $parcela->delete();

        // Retornar la respuesta con la parcela eliminada
        return response()->json([
            'status' => 'success',
            'data' => $parcela,
        ], 200); // 200 OK
    }
}
