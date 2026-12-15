<?php

namespace App\Http\Controllers;

use App\Actions\PublicarRecetaInventario;
use App\Http\Requests\ConsultaTratamientoAplicacionRequest;
use App\Http\Requests\RecetaInventarioRequest;
use App\Http\Resources\RecetaInventarioResource;
use App\Models\Cultivo;
use App\Models\Tratamiento;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TratamientoInventarioController extends Controller
{
    use ApiResponser;

    public function index(ConsultaTratamientoAplicacionRequest $request): JsonResponse
    {
        $query = Tratamiento::whereHas('versionesInventario')->with(['recetaVigente.productos', 'cultivos:id,nombre']);
        foreach (['tipo_id', 'estado'] as $campo) {
            if (($valor = $request->validated($campo)) !== null) {
                $query->where($campo, $valor);
            }
        }
        if (($texto = $request->validated('search')) !== null) {
            $query->where('descripcion', 'like', "%{$texto}%");
        }
        $pagina = $query->orderBy('id')->paginate($request->perPage(), page: $request->pageNumber())
            ->through(fn (Tratamiento $tratamiento) => $this->datos($tratamiento, $request));

        return $this->paginatedResponse(JsonResource::collection($pagina), $pagina);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $tratamiento = Tratamiento::whereHas('versionesInventario')->with(['recetaVigente.productos', 'cultivos:id,nombre'])->findOrFail($id);

        return response()->json(['status' => 'success', 'data' => $this->datos($tratamiento, $request)]);
    }

    public function versiones(ConsultaTratamientoAplicacionRequest $request, int $id): JsonResponse
    {
        $tratamiento = Tratamiento::whereHas('versionesInventario')->findOrFail($id);
        $pagina = $tratamiento->versionesInventario()->with('productos')->latest('numero')
            ->paginate($request->perPage(), page: $request->pageNumber());

        return $this->paginatedResponse(RecetaInventarioResource::collection($pagina), $pagina);
    }

    public function store(RecetaInventarioRequest $request, PublicarRecetaInventario $publicar): JsonResponse
    {
        $datos = $request->validated();
        $tratamiento = DB::transaction(function () use ($datos, $request, $publicar) {
            $cultivos = Cultivo::whereKey($datos['cultivos'])->orderBy('id')->sharedLock()->get();
            if ($cultivos->count() !== count($datos['cultivos']) || $cultivos->contains(fn ($cultivo) => $cultivo->tipo_id != $datos['tipo_id'])) {
                throw ValidationException::withMessages(['cultivos' => 'Todos los cultivos deben pertenecer al tipo seleccionado.']);
            }
            $tratamiento = Tratamiento::create([
                'tipo_id' => $datos['tipo_id'], 'descripcion' => $datos['descripcion'], 'estado' => 1,
            ]);
            $tratamiento->cultivos()->attach($cultivos->modelKeys());
            $publicar($tratamiento, $request->user('api'), $datos['productos'], motivo: $datos['motivo'] ?? null);

            return $tratamiento->load(['recetaVigente.productos', 'cultivos:id,nombre']);
        }, attempts: 3);

        return response()->json(['status' => 'success', 'data' => $this->datos($tratamiento, $request)], 201);
    }

    public function receta(RecetaInventarioRequest $request, int $id, PublicarRecetaInventario $publicar): JsonResponse
    {
        $version = DB::transaction(function () use ($request, $id, $publicar) {
            $tratamiento = Tratamiento::whereHas('versionesInventario')->lockForUpdate()->findOrFail($id);
            if ((int) $tratamiento->estado !== 1) {
                throw new HttpResponseException(response()->json(['message' => 'El tratamiento está terminado.'], 409));
            }

            return $publicar($tratamiento, $request->user('api'), $request->validated('productos'),
                (int) $request->validated('version_esperada'), $request->validated('motivo'));
        }, attempts: 3);

        return response()->json(['status' => 'success', 'data' => new RecetaInventarioResource($version->loadMissing('productos'))],
            $version->wasRecentlyCreated ? 201 : 200);
    }

    public function update(RecetaInventarioRequest $request, int $id): JsonResponse
    {
        $tratamiento = DB::transaction(function () use ($request, $id) {
            $tratamiento = Tratamiento::whereHas('versionesInventario')->lockForUpdate()->findOrFail($id);
            $anterior = $tratamiento->descripcion;
            $tratamiento->descripcion = $request->validated('descripcion');
            if ($tratamiento->isDirty('descripcion')) {
                $tratamiento->save();
                DB::table('tratamiento_inventario_cambios')->insert([
                    'tratamiento_id' => $id, 'actor_id' => $request->user('api')->id, 'ocurrido_en' => now('UTC'),
                    'descripcion_anterior' => $anterior, 'descripcion_nueva' => $tratamiento->descripcion,
                ]);
            }

            return $tratamiento->load(['recetaVigente.productos', 'cultivos:id,nombre']);
        }, attempts: 3);

        return response()->json(['status' => 'success', 'data' => $this->datos($tratamiento, $request)]);
    }

    public function finalizar(Request $request, int $id): JsonResponse
    {
        $tratamiento = DB::transaction(function () use ($id) {
            $tratamiento = Tratamiento::whereHas('versionesInventario')->lockForUpdate()->findOrFail($id);
            $fin = now('UTC');
            if ((int) $tratamiento->estado !== 1 || $fin->lte($tratamiento->recetaVigente->vigente_desde)) {
                throw new HttpResponseException(response()->json(['message' => 'El tratamiento no se puede finalizar en este momento.'], 409));
            }
            $tratamiento->forceFill(['estado' => 2, 'inventario_finalizado_en' => $fin->format('Y-m-d H:i:s.u')])->saveOrFail();

            return $tratamiento->load(['recetaVigente.productos', 'cultivos:id,nombre']);
        }, attempts: 3);

        return response()->json(['status' => 'success', 'data' => $this->datos($tratamiento, $request)]);
    }

    private function datos(Tratamiento $tratamiento, Request $request): array
    {
        return [
            'id' => $tratamiento->id, 'tipo_id' => $tratamiento->tipo_id, 'descripcion' => $tratamiento->descripcion,
            'estado' => $tratamiento->estado, 'finalizado_en' => $tratamiento->inventario_finalizado_en?->toISOString(),
            'cultivos' => $tratamiento->cultivos->map->only(['id', 'nombre']),
            'receta' => (new RecetaInventarioResource($tratamiento->recetaVigente))->resolve($request),
        ];
    }
}
