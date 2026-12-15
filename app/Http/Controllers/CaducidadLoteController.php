<?php

namespace App\Http\Controllers;

use App\Actions\ActualizarIncidenciasInventario;
use App\Http\Requests\PaginationRequest;
use App\Http\Requests\RectificarCaducidadRequest;
use App\Models\LoteInventario;
use App\Models\Producto;
use App\Traits\ApiResponser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CaducidadLoteController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request, LoteInventario $lote): JsonResponse
    {
        $pagina = DB::table('rectificaciones_caducidad')->where('lote_id', $lote->id)->latest('id')
            ->paginate($request->perPage(), page: $request->pageNumber())
            ->through(fn ($fila) => array_replace((array) $fila, [
                'ocurrida_en' => Carbon::parse($fila->ocurrida_en, 'UTC')->toISOString(),
            ]));

        return $this->paginatedResponse(JsonResource::collection($pagina), $pagina);
    }

    public function update(RectificarCaducidadRequest $request, LoteInventario $lote, ActualizarIncidenciasInventario $incidencias): JsonResponse
    {
        $datos = $request->validated();
        $resultado = DB::transaction(function () use ($request, $lote, $datos, $incidencias) {
            Producto::whereKey($lote->producto_id)->lockForUpdate()->firstOrFail();
            $registro = LoteInventario::lockForUpdate()->findOrFail($lote->id);
            $anterior = $registro->caduca_el?->toDateString();
            $version = (int) DB::table('rectificaciones_caducidad')->where('lote_id', $lote->id)->max('id');
            if ($version !== (int) $datos['caducidad_version']) {
                throw new HttpResponseException(response()->json([
                    'code' => 'CADUCIDAD_DESACTUALIZADA', 'message' => 'La caducidad cambió. Consulta de nuevo el lote.',
                    'caduca_el' => $anterior, 'caducidad_version' => $version,
                ], 409));
            }
            if ($anterior !== $datos['caduca_el']) {
                $version = DB::table('rectificaciones_caducidad')->insertGetId([
                    'lote_id' => $lote->id, 'actor_id' => $request->user('api')->id, 'motivo' => $datos['motivo'],
                    'caducidad_anterior' => $anterior, 'caducidad_nueva' => $datos['caduca_el'],
                ]);
                $registro->updateOrFail(['caduca_el' => $datos['caduca_el']]);
                $incidencias([$registro->producto_id]);
            }

            return ['lote_id' => $lote->id, 'caduca_el' => $datos['caduca_el'], 'caducidad_version' => $version];
        }, attempts: 3);

        return response()->json(['status' => 'success', 'data' => $resultado]);
    }
}
