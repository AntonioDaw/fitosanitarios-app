<?php

namespace App\Http\Controllers;

use App\Actions\ActualizarIncidenciasInventario;
use App\Actions\AjustarInventario;
use App\Enums\TipoOperacionInventario;
use App\Http\Requests\AjusteInventarioRequest;
use App\Actions\RegistrarMovimientoInventario;
use App\Actions\RegistrarRecepcionInventario;
use App\Http\Requests\ConsultaInventarioRequest;
use App\Http\Requests\RecepcionInventarioRequest;
use App\Models\Adquisicion;
use App\Models\LoteInventario;
use App\Models\Producto;
use App\Traits\ApiResponser;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class InventarioController extends Controller
{
    use ApiResponser;

    public function ajustar(AjusteInventarioRequest $request, LoteInventario $lote, AjustarInventario $ajustar): JsonResponse
    {
        $resultado = $ajustar($lote->producto, $lote, $request->user('api'), TipoOperacionInventario::Ajuste, $request->validated());

        return response()->json(['status' => 'success', 'data' => $resultado], $resultado['operacion_id'] ? 201 : 200);
    }

    public function bajaLote(AjusteInventarioRequest $request, LoteInventario $lote, AjustarInventario $ajustar): JsonResponse
    {
        $resultado = $ajustar($lote->producto, $lote, $request->user('api'), TipoOperacionInventario::BajaLote, $request->validated());

        return response()->json(['status' => 'success', 'data' => $resultado], 201);
    }

    public function bajaProducto(AjusteInventarioRequest $request, Producto $producto, AjustarInventario $ajustar): JsonResponse
    {
        $resultado = $ajustar($producto, null, $request->user('api'), TipoOperacionInventario::BajaProducto, $request->validated());

        return response()->json(['status' => 'success', 'data' => $resultado], 201);
    }

    public function minimo(AjusteInventarioRequest $request, Producto $producto, ActualizarIncidenciasInventario $incidencias): JsonResponse
    {
        $registro = DB::transaction(function () use ($request, $producto, $incidencias) {
            $registro = Producto::whereNotNull('unidad_base')->lockForUpdate()->findOrFail($producto->id);
            $registro->forceFill(['stock_minimo' => $request->validated('stock_minimo')])->saveOrFail();
            $incidencias([$registro->id]);

            return $registro;
        }, attempts: 3);

        return response()->json(['status' => 'success', 'data' => ['producto_id' => $registro->id, 'stock_minimo' => $registro->stock_minimo]]);
    }

    public function store(RecepcionInventarioRequest $request, RegistrarRecepcionInventario $recepcion, RegistrarMovimientoInventario $movimiento): JsonResponse
    {
        $resultado = $recepcion($request->validated(), $request->user('api'), $movimiento);
        $entrada = $resultado['adquisicion'];

        return response()->json(['status' => 'success', 'message' => 'Adquisición registrada.', 'data' => [
            'id' => $entrada->id,
            'operacion_id' => $entrada->operacion_id,
            'lote_id' => $entrada->lote_id,
            'proveedor_id' => $entrada->proveedor_id,
            'partida_id' => $resultado['partida_id'],
            'movimiento_id' => $resultado['movimiento_id'],
            'cantidad' => $entrada->cantidad,
            'precio_total' => $entrada->precio_total,
            'coste_unitario' => Adquisicion::costeUnitario($entrada->precio_total, $entrada->cantidad),
            'moneda' => $entrada->moneda,
            'fecha_adquisicion' => $entrada->fecha_adquisicion->toDateString(),
            'observaciones' => $entrada->observaciones,
        ]], 201);
    }

    public function productos(ConsultaInventarioRequest $request): JsonResponse
    {
        $hoy = $this->hoy();
        $fisico = 'COALESCE(s.stock_fisico, 0)';
        $utilizable = 'COALESCE(s.stock_actual_utilizable, 0)';
        $pendiente = 'COALESCE(d.consumo_pendiente, 0)';
        $proyectado = "($utilizable - $pendiente)";
        if (DB::getDriverName() === 'sqlite') {
            // La afinidad NUMERIC puede producir residuos binarios al sumar en SQLite.
            $utilizable = "ROUND($utilizable, 6)";
            $proyectado = "ROUND($proyectado, 6)";
        }
        $estado = "CASE WHEN $proyectado < 0 THEN 'deficit_proyectado'
            WHEN p.stock_minimo IS NULL THEN 'sin_minimo'
            WHEN $utilizable < p.stock_minimo THEN 'bajo_minimo_actual'
            WHEN $proyectado < p.stock_minimo THEN 'bajo_minimo_proyectado' ELSE 'ok' END";
        $demanda = DB::table('aplicacion_inventario_consumos as c')
            ->join('aplicaciones_inventario as a', 'a.id', '=', 'c.aplicacion_id')
            ->where('a.estado_flujo', 'pendiente')
            ->when($request->validated('producto_id'), fn (Builder $q, $id) => $q->where('c.producto_id', $id))
            ->groupBy('c.producto_id')->selectRaw('c.producto_id, SUM(c.cantidad) AS consumo_pendiente');
        $query = DB::table('productos as p')
            ->leftJoinSub($this->saldos('producto_id', $hoy, $request->validated('producto_id')), 's', 's.grupo_id', '=', 'p.id')
            ->leftJoinSub($demanda, 'd', 'd.producto_id', '=', 'p.id')
            ->whereNotNull('p.unidad_base')
            ->select('p.id', 'p.nombre', 'p.unidad_base', 'p.stock_minimo')
            ->selectRaw("$fisico AS stock_fisico, $utilizable AS stock_actual_utilizable,
                $pendiente AS consumo_pendiente, $proyectado AS stock_tras_aprobacion, ($estado) AS estado_inventario");
        if (($filtro = $request->validated('estado')) !== null) {
            $query->whereRaw("($estado) = ?", [$filtro]);
        }
        $this->filtros($query, $request, ['producto_id' => 'p.id'], ['p.nombre']);

        return $this->saldosPaginados($query, $request, 'p.id', 'producto_id', $hoy, function (array $row): array {
            $minimo = $row['stock_minimo'];
            $bajo = $minimo !== null && BigDecimal::of($row['stock_actual_utilizable'])->compareTo((string) $minimo) < 0;
            $row['stock_minimo'] = $minimo === null ? null : $this->decimal($minimo, 6);
            $row['bajo_minimo_actual'] = $bajo;
            $row['bajo_minimo_proyectado'] = $minimo !== null && BigDecimal::of((string) $row['stock_tras_aprobacion'])->compareTo((string) $minimo) < 0;
            $row = $this->decimales($row, ['consumo_pendiente' => 6, 'stock_tras_aprobacion' => 6]);

            return $row;
        });
    }

    public function lotes(ConsultaInventarioRequest $request, Producto $producto): JsonResponse
    {
        abort_if($producto->unidad_base === null, 404);
        $hoy = $this->hoy();
        $query = DB::table('lotes_inventario as l')
            ->leftJoinSub($this->saldos('lote_id', $hoy, $producto->id), 's', 's.grupo_id', '=', 'l.id')
            ->where('l.producto_id', $producto->id)
            ->select('l.id', 'l.producto_id', 'l.numero_fabricacion as numero_lote', 'l.caduca_el as caducidad')
            ->selectRaw('COALESCE(s.stock_fisico, 0) AS stock_fisico, COALESCE(s.stock_actual_utilizable, 0) AS stock_actual_utilizable');
        $caducado = $request->validated('caducado');
        if ((bool) $caducado) {
            $query->where('l.caduca_el', '<', $hoy);
        } elseif ($caducado !== null) {
            $query->where(fn (Builder $q) => $q->whereNull('l.caduca_el')->orWhere('l.caduca_el', '>=', $hoy));
        }
        $this->filtros($query, $request, [], ['l.numero_fabricacion']);

        return $this->saldosPaginados($query, $request, 'l.id', 'lote_id', $hoy, fn (array $row): array => $row + [
            'unidad_base' => $producto->unidad_base->value,
            'caducado' => $row['caducidad'] !== null && $row['caducidad'] < $hoy,
        ]);
    }

    public function partidas(ConsultaInventarioRequest $request, LoteInventario $lote): JsonResponse
    {
        $query = DB::table('partidas_inventario as p')
            ->where('p.lote_id', $lote->id)
            ->select('p.id', 'p.adquisicion_id', 'p.operacion_origen_id', 'p.fecha_fifo', 'p.moneda',
                'p.cantidad_disponible', 'p.valor_disponible', 'p.coste_unitario_indicado')
            ->leftJoin('adquisiciones as a', 'a.id', '=', 'p.adquisicion_id')
            ->leftJoin('proveedors as pr', 'pr.id', '=', 'a.proveedor_id')
            ->addSelect('pr.nombre as proveedor', 'a.fecha_adquisicion');
        $this->filtros($query, $request, [], ['pr.nombre']);
        $page = $this->pagina($query, $request, 'p.id')->through(fn ($row) => $this->decimales((array) $row, [
            'cantidad_disponible' => 6, 'valor_disponible' => 2, 'coste_unitario_indicado' => 6,
        ]));

        return $this->paginatedResponse(JsonResource::collection($page), $page);
    }

    public function adquisiciones(ConsultaInventarioRequest $request): JsonResponse
    {
        $query = DB::table('adquisiciones as a')
            ->join('lotes_inventario as l', 'l.id', '=', 'a.lote_id')
            ->join('productos as p', 'p.id', '=', 'l.producto_id')
            ->join('proveedors as pr', 'pr.id', '=', 'a.proveedor_id')
            ->join('operaciones_inventario as o', 'o.id', '=', 'a.operacion_id')
            ->select('a.id', 'a.operacion_id', 'o.actor_id', 'o.ocurrida_en', 'a.lote_id', 'l.producto_id',
                'l.numero_fabricacion as numero_lote', 'l.caduca_el as caducidad', 'p.nombre as producto', 'p.unidad_base',
                'a.proveedor_id', 'pr.nombre as proveedor', 'a.cantidad', 'a.precio_total', 'a.moneda', 'a.fecha_adquisicion', 'a.observaciones');
        $this->filtros($query, $request, ['producto_id' => 'l.producto_id', 'lote_id' => 'a.lote_id', 'proveedor_id' => 'a.proveedor_id'],
            ['p.nombre', 'pr.nombre', 'l.numero_fabricacion'], 'a.fecha_adquisicion');
        $page = $this->pagina($query, $request, 'a.id', 'fecha_adquisicion')->through(function ($item): array {
            $row = $this->decimales((array) $item, ['cantidad' => 6, 'precio_total' => 2]);

            return $row + ['coste_unitario' => Adquisicion::costeUnitario($row['precio_total'], $row['cantidad'])];
        });

        return $this->paginatedResponse(JsonResource::collection($page), $page);
    }

    public function movimientos(ConsultaInventarioRequest $request): JsonResponse
    {
        $query = DB::table('movimientos_inventario as m')
            ->join('operaciones_inventario as o', 'o.id', '=', 'm.operacion_id')
            ->join('partidas_inventario as pt', 'pt.id', '=', 'm.partida_id')
            ->join('lotes_inventario as l', 'l.id', '=', 'pt.lote_id')
            ->join('productos as p', 'p.id', '=', 'm.producto_id')
            ->select('m.id', 'm.operacion_id', 'o.tipo', 'o.actor_id', 'o.ocurrida_en', 'o.motivo',
                'm.producto_id', 'p.nombre as producto', 'p.unidad_base', 'm.partida_id', 'pt.lote_id',
                'l.numero_fabricacion as numero_lote', 'pt.adquisicion_id', 'pt.moneda', 'm.cantidad_delta', 'm.valor_delta',
                'm.aplicacion_id', 'm.consumo_id', 'm.movimiento_revertido_id');
        $this->filtros($query, $request, ['producto_id' => 'm.producto_id', 'lote_id' => 'pt.lote_id', 'tipo' => 'o.tipo'],
            ['p.nombre', 'l.numero_fabricacion'], 'o.ocurrida_en');
        $page = $this->pagina($query, $request, 'm.id', 'ocurrida_en')->through(fn ($row) => $this->decimales((array) $row, [
            'cantidad_delta' => 6, 'valor_delta' => 2,
        ]));

        return $this->paginatedResponse(JsonResource::collection($page), $page);
    }

    private function hoy(): string
    {
        return now('Europe/Madrid')->toDateString();
    }

    private function saldos(string $grupo, string $hoy, ?int $productoId = null): Builder
    {
        return DB::table('partidas_inventario as pt')
            ->join('lotes_inventario as lt', 'lt.id', '=', 'pt.lote_id')
            ->when($productoId !== null, fn (Builder $q) => $q->where('pt.producto_id', $productoId))
            ->groupBy("pt.$grupo")->select("pt.$grupo as grupo_id")
            ->selectRaw('SUM(pt.cantidad_disponible) AS stock_fisico')
            ->selectRaw('SUM(CASE WHEN lt.caduca_el IS NULL OR lt.caduca_el >= ? THEN pt.cantidad_disponible ELSE 0 END) AS stock_actual_utilizable', [$hoy]);
    }

    /** Carga importes solo para administradores y en una consulta por página, separados por moneda. */
    private function saldosPaginados(Builder $query, ConsultaInventarioRequest $request, string $id, string $grupo, string $hoy, callable $transform): JsonResponse
    {
        return DB::transaction(fn () => $this->leerPaginaDeSaldos($query, $request, $id, $grupo, $hoy, $transform));
    }

    private function leerPaginaDeSaldos(Builder $query, ConsultaInventarioRequest $request, string $id, string $grupo, string $hoy, callable $transform): JsonResponse
    {
        $page = $this->pagina($query, $request, $id);
        $economia = $request->user('api')->role === 'admin';
        $valores = collect();
        $versiones = collect();
        if ($economia && $page->isNotEmpty()) {
            $valores = DB::table('partidas_inventario as pt')
                ->join('lotes_inventario as lt', 'lt.id', '=', 'pt.lote_id')
                ->whereIn("pt.$grupo", $page->pluck('id'))
                ->groupBy("pt.$grupo", 'pt.moneda')->orderBy('pt.moneda')->select("pt.$grupo as grupo_id", 'pt.moneda')
                ->selectRaw('SUM(pt.valor_disponible) AS valor_fisico')
                ->selectRaw('SUM(CASE WHEN lt.caduca_el IS NULL OR lt.caduca_el >= ? THEN pt.valor_disponible ELSE 0 END) AS valor_utilizable', [$hoy])
                ->get()->groupBy('grupo_id');
            if ($grupo === 'lote_id') {
                $versiones = DB::table('movimientos_inventario as m')->join('partidas_inventario as pt', 'pt.id', '=', 'm.partida_id')
                    ->whereIn('pt.lote_id', $page->pluck('id'))->groupBy('pt.lote_id')
                    ->selectRaw('pt.lote_id, MAX(m.id) AS version')->pluck('version', 'lote_id');
            }
        }
        $page->through(function ($item) use ($transform, $economia, $valores, $grupo, $versiones): array {
            $row = $transform($this->decimales((array) $item, ['stock_fisico' => 6, 'stock_actual_utilizable' => 6]));
            if ($economia) {
                $row['valoraciones'] = $valores->get($row['id'], collect())->map(fn ($valor) => [
                    'moneda' => $valor->moneda, 'valor_fisico' => $this->decimal($valor->valor_fisico, 2),
                    'valor_utilizable' => $this->decimal($valor->valor_utilizable, 2),
                ])->all();
                if ($grupo === 'lote_id') {
                    $row['saldo_version'] = (int) $versiones->get($row['id'], 0);
                }
            }

            return $row;
        });

        return $this->paginatedResponse(JsonResource::collection($page), $page);
    }

    private function filtros(Builder $query, ConsultaInventarioRequest $request, array $columns, array $searchColumns, ?string $date = null): void
    {
        foreach ($columns as $param => $column) {
            if (($value = $request->validated($param)) !== null) {
                $query->where($column, $value);
            }
        }
        $search = $request->validated('search');
        if ($search !== null && $search !== '') {
            $query->where(function (Builder $q) use ($searchColumns, $search): void {
                foreach ($searchColumns as $column) {
                    $q->orWhere($column, 'like', "%$search%");
                }
            });
        }
        if ($date !== null && ($desde = $request->validated('desde')) !== null) {
            $query->where($date, '>=', $date === 'o.ocurrida_en'
                ? Carbon::parse($desde, 'Europe/Madrid')->utc()->toDateTimeString()
                : $desde);
        }
        if ($date !== null && ($hasta = $request->validated('hasta')) !== null) {
            $limite = Carbon::parse($hasta, 'Europe/Madrid')->addDay();
            $query->where($date, '<', $date === 'o.ocurrida_en' ? $limite->utc()->toDateTimeString() : $limite->toDateString());
        }
    }

    private function pagina(Builder $query, ConsultaInventarioRequest $request, string $id, string $default = 'id'): LengthAwarePaginator
    {
        $sort = $request->validated('sort_by', $default);
        $dir = $request->validated('sort_dir', $default === 'id' ? 'asc' : 'desc');
        $query->orderBy($sort === 'id' ? $id : $sort, $dir);
        if ($sort !== 'id') {
            $query->orderBy($id, $dir);
        }

        return $query->paginate($request->perPage(), page: $request->pageNumber());
    }

    private function decimal(mixed $value, int $scale): string
    {
        return (string) BigDecimal::of((string) $value)->toScale($scale, RoundingMode::HALF_UP);
    }

    private function decimales(array $row, array $escalas): array
    {
        foreach ($escalas as $campo => $escala) {
            if ($row[$campo] !== null) {
                $row[$campo] = $this->decimal($row[$campo], $escala);
            }
        }

        return $row;
    }
}
