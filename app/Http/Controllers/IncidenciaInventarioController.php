<?php

namespace App\Http\Controllers;

use App\Enums\SeveridadIncidencia;
use App\Http\Requests\PaginationRequest;
use App\Models\IncidenciaInventario;
use App\Models\User;
use App\Notifications\IncidenciaStock;
use App\Traits\ApiResponser;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Validation\Rule;

class IncidenciaInventarioController extends Controller
{
    use ApiResponser;

    public function index(PaginationRequest $request): JsonResponse
    {
        $datos = $request->validate([
            'producto_id' => ['sometimes', 'integer', 'min:1'],
            'estado' => ['sometimes', 'in:abierta,resuelta'],
            'severidad' => ['sometimes', Rule::enum(SeveridadIncidencia::class)],
        ]);
        $pagina = IncidenciaInventario::with('producto:id,nombre')
            ->when(isset($datos['producto_id']), fn ($q) => $q->where('producto_id', $datos['producto_id']))
            ->when(isset($datos['severidad']), fn ($q) => $q->where('severidad', $datos['severidad']))
            ->when(($datos['estado'] ?? null) === 'abierta', fn ($q) => $q->whereNull('resuelta_en'))
            ->when(($datos['estado'] ?? null) === 'resuelta', fn ($q) => $q->whereNotNull('resuelta_en'))
            ->latest('abierta_en')->latest('id')->paginate($request->perPage(), page: $request->pageNumber())
            ->through(fn ($incidencia) => [
                'id' => $incidencia->id, 'producto_id' => $incidencia->producto_id, 'producto' => $incidencia->producto->nombre,
                'severidad' => $incidencia->severidad->value, 'abierta_en' => $incidencia->abierta_en->toISOString(),
                'resuelta_en' => $incidencia->resuelta_en?->toISOString(), 'evaluada_en' => $incidencia->evaluada_en?->toISOString(),
                'stock_utilizable' => $incidencia->stock_utilizable, 'stock_proyectado' => $incidencia->stock_proyectado,
                'stock_minimo' => $incidencia->stock_minimo,
            ]);

        return $this->paginatedResponse(JsonResource::collection($pagina), $pagina);
    }

    public function notificaciones(PaginationRequest $request): JsonResponse
    {
        $pagina = $this->buzon($request)->latest('created_at')->latest('id')
            ->paginate($request->perPage(), page: $request->pageNumber())
            ->through(fn ($notificacion) => [
                'id' => $notificacion->id, 'creada_en' => $notificacion->created_at->toISOString(),
                'leida_en' => $notificacion->read_at?->toISOString(),
            ] + $notificacion->data);

        return $this->paginatedResponse(JsonResource::collection($pagina), $pagina);
    }

    public function noLeidas(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => ['no_leidas' => $this->buzon($request)->whereNull('read_at')->count()]]);
    }

    public function leer(Request $request, string $id): JsonResponse
    {
        $this->buzon($request)->findOrFail($id)->markAsRead();

        return response()->json(['status' => 'success', 'data' => ['id' => $id]]);
    }

    public function leerTodas(Request $request): JsonResponse
    {
        $total = $this->buzon($request)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['status' => 'success', 'data' => ['marcadas' => $total]]);
    }

    /** @return MorphMany<DatabaseNotification, User> */
    private function buzon(Request $request): MorphMany
    {
        $usuario = $request->user('api');
        abort_unless($usuario->activo, 403);

        return $usuario->notifications()->where('type', IncidenciaStock::TIPO);
    }
}
