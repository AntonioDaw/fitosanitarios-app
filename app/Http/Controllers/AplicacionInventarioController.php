<?php

namespace App\Http\Controllers;

use App\Actions\ActualizarIncidenciasInventario;
use App\Actions\PrepararAplicacionInventario;
use App\Actions\RegistrarAplicacionPendiente;
use App\Actions\ResolverAplicacionInventario;
use App\Enums\EstadoAplicacionInventario;
use App\Http\Requests\AplicacionPendienteRequest;
use App\Http\Requests\ConsultaTratamientoAplicacionRequest;
use App\Http\Requests\ElegibilidadAplicacionRequest;
use App\Http\Requests\ResolverAplicacionInventarioRequest;
use App\Http\Resources\AplicacionInventarioResource;
use App\Models\AplicacionInventario;
use App\Models\Producto;
use App\Traits\ApiResponser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AplicacionInventarioController extends Controller
{
    use ApiResponser;

    public function index(ConsultaTratamientoAplicacionRequest $request): JsonResponse
    {
        $actor = $request->user('api');
        $query = AplicacionInventario::with(AplicacionInventarioResource::RELACIONES);
        if ($actor->role !== 'admin') {
            $query->where('autor_id', $actor->id);
        }
        foreach (['estado' => 'estado_flujo', 'tratamiento_id' => 'tratamiento_id', 'fecha_realizacion' => 'fecha_realizacion'] as $param => $campo) {
            if (($valor = $request->validated($param)) !== null) {
                $query->where($campo, $valor);
            }
        }
        $pagina = $query->latest('fecha_realizacion')->latest('id')->paginate($request->perPage(), page: $request->pageNumber());

        return $this->paginatedResponse(AplicacionInventarioResource::collection($pagina), $pagina);
    }

    public function show(Request $request, AplicacionInventario $aplicacion): JsonResponse
    {
        Gate::authorize('view', $aplicacion);

        return $this->respuesta($aplicacion, economia: $request->user('api')->role === 'admin');
    }

    public function store(AplicacionPendienteRequest $request, RegistrarAplicacionPendiente $registrar): JsonResponse
    {
        return $this->respuesta($registrar($request->validated(), $request->user('api')), 201);
    }

    public function elegibilidad(ElegibilidadAplicacionRequest $request, int $id, PrepararAplicacionInventario $preparar): JsonResponse
    {
        $resultado = $preparar->elegibilidad($id, $request->validated(), $request->pageNumber(), $request->perPage());
        $pagina = $resultado['pagina'];
        $respuesta = $this->paginatedResponse(JsonResource::collection($pagina), $pagina);

        return $respuesta->setData($respuesta->getData(true) + ['version' => $resultado['version']]);
    }

    public function previsualizar(AplicacionPendienteRequest $request, PrepararAplicacionInventario $preparar): JsonResponse
    {
        $datos = DB::transaction(fn () => $preparar->preparar($request->validated(), $request->user('api')));

        return response()->json(['status' => 'success', 'data' => $datos]);
    }

    public function rechazar(Request $request, AplicacionInventario $aplicacion, ActualizarIncidenciasInventario $incidencias): JsonResponse
    {
        Gate::authorize('resolve', $aplicacion);
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:4000']]);
        $rechazada = DB::transaction(function () use ($request, $aplicacion, $datos, $incidencias) {
            $registro = AplicacionInventario::lockForUpdate()->findOrFail($aplicacion->id);
            if ($registro->estado_flujo !== EstadoAplicacionInventario::Pendiente) {
                throw new HttpResponseException(response()->json(['message' => 'Solo se pueden rechazar aplicaciones pendientes.'], 409));
            }
            $productos = $registro->productos()->pluck('producto_id')->all();
            Producto::whereKey($productos)->orderBy('id')->lockForUpdate()->get(['id']);
            $registro->update([
                'estado_flujo' => EstadoAplicacionInventario::Rechazada, 'rechazada_por' => $request->user('api')->id,
                'rechazada_en' => now('UTC'), 'motivo_rechazo' => $datos['motivo'] ?? null,
            ]);
            $incidencias($productos);

            return $registro;
        }, attempts: 3);

        return $this->respuesta($rechazada);
    }

    public function propuesta(AplicacionInventario $aplicacion, ResolverAplicacionInventario $resolver): JsonResponse
    {
        Gate::authorize('resolve', $aplicacion);

        return response()->json(['status' => 'success', 'data' => $resolver->propuesta($aplicacion)]);
    }

    public function previsualizarAsignaciones(ResolverAplicacionInventarioRequest $request, AplicacionInventario $aplicacion, ResolverAplicacionInventario $resolver): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $resolver->propuesta($aplicacion, $request->validated('asignaciones'))]);
    }

    public function aprobar(ResolverAplicacionInventarioRequest $request, AplicacionInventario $aplicacion, ResolverAplicacionInventario $resolver): JsonResponse
    {
        return $this->respuesta($resolver->aprobar($aplicacion, $request->user('api'), $request->validated()), economia: true);
    }

    public function anular(ResolverAplicacionInventarioRequest $request, AplicacionInventario $aplicacion, ResolverAplicacionInventario $resolver): JsonResponse
    {
        return $this->respuesta($resolver->anular($aplicacion, $request->user('api'), $request->validated()), economia: true);
    }

    private function respuesta(AplicacionInventario $aplicacion, int $codigo = 200, bool $economia = false): JsonResponse
    {
        $aplicacion->loadMissing(AplicacionInventarioResource::RELACIONES);
        if ($economia) {
            $aplicacion->loadMissing('operaciones.movimientos.partida:id,lote_id,adquisicion_id,moneda');
        }

        return response()->json(['status' => 'success', 'data' => new AplicacionInventarioResource(
            $aplicacion
        )], $codigo);
    }
}
