<?php

namespace App\Actions;

use App\Enums\UnidadBaseInventario;
use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Sector;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrepararAplicacionInventario
{
    /**
     * La consulta incluye todos los sectores de las parcelas que tienen algún sector compatible.
     *
     * @return array{pagina: LengthAwarePaginator, version: array}
     */
    public function elegibilidad(int $id, array $datos, int $pagina, int $porPagina): array
    {
        return DB::transaction(function () use ($id, $datos, $pagina, $porPagina) {
            $tratamiento = Tratamiento::whereHas('versionesInventario')->findOrFail($id);
            $version = $this->resolverVersion($tratamiento, $datos);
            $cultivos = $this->cultivos($tratamiento);
            $parcelas = Parcela::where('activo', true)->whereHas('sectors', fn ($query) => $query
                ->where('activo', true)->whereHas('cultivos', fn ($cultivosQuery) => $cultivosQuery
                ->whereIn('cultivos.id', $cultivos)->where('cultivos.tipo_id', $tratamiento->tipo_id)))
                ->when($datos['search'] ?? null, fn ($query, $texto) => $query->where(function ($filtro) use ($texto) {
                    $filtro->where('nombre', 'like', "%$texto%")->orWhere('numero_parcela', 'like', "%$texto%");
                }))->orderBy('id')->paginate($porPagina, ['id', 'nombre', 'numero_parcela'], page: $pagina);
            $sectores = $this->sectores($parcelas->getCollection()->pluck('id')->all(), $cultivos, $tratamiento->tipo_id);

            $parcelas->through(function (Parcela $parcela) use ($sectores): array {
                $todos = $sectores[$parcela->id] ?? [];

                return [
                    'id' => $parcela->id, 'nombre' => $parcela->nombre, 'numero_parcela' => $parcela->numero_parcela,
                    'sectores' => array_map(fn (array $sector) => array_intersect_key($sector,
                        array_flip(['id', 'numero_sector', 'plantado', 'compatible'])), $todos),
                    'cobertura_completa' => $todos !== [] && ! in_array(false, array_column($todos, 'compatible'), true),
                ];
            });

            return ['pagina' => $parcelas, 'version' => $this->referencia($version)];
        });
    }

    /** El registro adquiere los bloqueos antes de preparar la misma copia que devuelve la previsualización. */
    public function preparar(array $datos, User $autor, bool $bloquear = false): array
    {
        $consulta = Tratamiento::whereHas('versionesInventario');
        $tratamiento = ($bloquear ? $consulta->sharedLock() : $consulta)->findOrFail($datos['tratamiento_id']);
        $version = $this->resolverVersion($tratamiento, $datos);
        $receta = $version->productos()->orderBy('producto_id')->get();
        if ($receta->isEmpty()) {
            throw ValidationException::withMessages(['version_id' => 'La versión no tiene una receta completa.']);
        }
        if ($receta->count() * count($datos['parcelas']) > 1000) {
            throw ValidationException::withMessages(['parcelas' => 'Una aplicación admite hasta 1.000 combinaciones de parcela y producto.']);
        }
        if ($bloquear) {
            Producto::whereKey($receta->pluck('producto_id')->all())->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $idsParcelas = array_unique(array_map('intval', array_column($datos['parcelas'], 'parcela_id')));
        sort($idsParcelas);
        $consultaParcelas = Parcela::whereKey($idsParcelas)->orderBy('id');
        if ($bloquear) {
            $consultaParcelas->lockForUpdate();
        }
        $parcelasActivas = $consultaParcelas->get(['id', 'activo'])->keyBy('id');
        foreach ($datos['parcelas'] as $indice => $entrada) {
            if (! ($parcelasActivas[(int) $entrada['parcela_id']]->activo ?? false)) {
                throw ValidationException::withMessages(["parcelas.$indice.parcela_id" => 'La parcela no está activa.']);
            }
        }
        $territorio = $this->sectores($idsParcelas, $this->cultivos($tratamiento, $bloquear), $tratamiento->tipo_id, $bloquear);
        $agua = BigDecimal::zero()->toScale(6);
        $totales = $parcelas = [];
        foreach ($datos['parcelas'] as $indice => $entrada) {
            $parcela = (int) $entrada['parcela_id'];
            $elegidos = array_map('intval', $entrada['sectores_ids']);
            $todos = $territorio[$parcela] ?? [];
            $this->validarTerritorio($entrada['cobertura'], $elegidos, $todos, $indice);
            $litros = BigDecimal::of($entrada['litros_agua'])->toScale(6);
            $agua = $agua->plus($litros);
            $consumos = [];
            foreach ($receta as $linea) {
                $cantidad = $litros->multipliedBy($linea->dosis_por_litro)->dividedBy('1000', 6, RoundingMode::HALF_UP);
                if ($cantidad->isZero() || $cantidad->compareTo('999999999999.999999') > 0) {
                    throw ValidationException::withMessages(["parcelas.$indice.litros_agua" => 'El consumo queda fuera del rango decimal admitido.']);
                }
                $id = $linea->producto_id;
                $totales[$id] = ($totales[$id] ?? BigDecimal::zero())->plus($cantidad);
                $consumos[] = ['producto_id' => $id, 'cantidad' => (string) $cantidad];
            }
            $porSector = collect($todos)->keyBy('id');
            $parcelas[] = [
                'parcela_id' => $parcela, 'cobertura' => $entrada['cobertura'], 'litros_agua' => (string) $litros,
                'sectores_ids' => $elegidos, 'consumos' => $consumos,
                'variedades_por_sector' => array_map(fn (int $id) => [
                    'sector_id' => $id, 'cultivo_id' => $porSector[$id]['cultivo_id'],
                    'nombre' => $porSector[$id]['cultivo_nombre'],
                ], $elegidos),
            ];
        }

        $resumen = [
            'tratamiento_id' => $tratamiento->id, 'version_id' => $version->id, 'version' => $this->referencia($version),
            'fecha_realizacion' => $datos['fecha_realizacion'],
            'realizada_en' => isset($datos['realizada_en']) ? CarbonImmutable::parse($datos['realizada_en'])->toISOString() : null,
            'observaciones' => $datos['observaciones'] ?? null,
            'litros_totales' => (string) $agua, 'parcelas' => $parcelas,
            'productos' => $receta->map(fn ($linea) => [
                'producto_id' => $linea->producto_id, 'nombre' => $linea->nombre_producto, 'unidad_base' => $linea->unidad_base->value,
                'unidad_dosis' => $linea->unidad_base === UnidadBaseInventario::Litros ? 'ml/L' : 'g/L',
                'dosis_por_litro' => $linea->dosis_por_litro, 'cantidad_total' => (string) $totales[$linea->producto_id],
            ])->all(),
        ];
        $resumen['huella_previsualizacion'] = hash_hmac('sha256', json_encode([$autor->id, $resumen, $territorio], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return $resumen;
    }

    private function resolverVersion(Tratamiento $tratamiento, array $datos): TratamientoVersion
    {
        $this->validarFin($tratamiento, $datos);

        return $this->version($tratamiento, $datos);
    }

    private function referencia(TratamientoVersion $version): array
    {
        return ['id' => $version->id, 'numero' => $version->numero, 'vigente_desde' => $version->vigente_desde->toISOString()];
    }

    /** Un instante resuelve una sola vigencia. Una fecha ambigua exige un identificador explícito. */
    private function version(Tratamiento $tratamiento, array $datos): TratamientoVersion
    {
        $ahora = CarbonImmutable::now('UTC');
        $inicio = CarbonImmutable::parse($datos['fecha_realizacion'], 'Europe/Madrid')->startOfDay();
        $desde = $inicio->utc()->format('Y-m-d H:i:s.u');
        $versiones = $tratamiento->versionesInventario();
        if (isset($datos['realizada_en'])) {
            $instante = CarbonImmutable::parse($datos['realizada_en']);
            if ($instante->gt($ahora) || $instante->setTimezone('Europe/Madrid')->toDateString() !== $datos['fecha_realizacion']) {
                throw ValidationException::withMessages(['realizada_en' => 'La hora debe corresponder al día indicado y no puede ser futura.']);
            }
            $vigente = $versiones->where('vigente_desde', '<=', $instante->utc()->format('Y-m-d H:i:s.u'))->latest('vigente_desde')->first();
            if ($vigente === null || (isset($datos['version_id']) && $vigente->id !== (int) $datos['version_id'])) {
                throw ValidationException::withMessages(['version_id' => 'No corresponde a la receta vigente en ese instante.']);
            }

            return $vigente;
        }

        $anterior = (clone $versiones)->where('vigente_desde', '<=', $desde)->latest('vigente_desde')->first();
        $candidatas = $versiones->where('vigente_desde', '>', $desde)
            ->where('vigente_desde', '<', $inicio->addDay()->utc()->format('Y-m-d H:i:s.u'))
            ->where('vigente_desde', '<=', $ahora->format('Y-m-d H:i:s.u'))->orderBy('vigente_desde')->get();
        if ($anterior !== null) {
            $candidatas->prepend($anterior);
        }
        if (isset($datos['version_id'])) {
            $elegida = $candidatas->find((int) $datos['version_id']);
            if ($elegida !== null) {
                return $elegida;
            }
        } elseif ($candidatas->count() === 1 && $anterior !== null) {
            return $anterior;
        } elseif ($candidatas->isNotEmpty()) {
            throw new HttpResponseException(response()->json([
                'message' => 'Indica la hora de realización o selecciona explícitamente una receta válida para ese día.',
                'code' => 'RECETA_AMBIGUA',
                'versiones_validas' => $candidatas->map(fn ($v) => [
                    'id' => $v->id, 'numero' => $v->numero, 'vigente_desde' => $v->vigente_desde->toISOString(),
                ])->values(),
            ], 409));
        }

        throw ValidationException::withMessages(['version_id' => 'La receta no es válida para el día de realización.']);
    }

    private function validarFin(Tratamiento $tratamiento, array $datos): void
    {
        if ((int) $tratamiento->estado === 1) {
            return;
        }
        $fin = $tratamiento->inventario_finalizado_en;
        if ((int) $tratamiento->estado !== 2 || $fin === null) {
            throw ValidationException::withMessages(['tratamiento_id' => 'No se puede acreditar el periodo de vigencia del tratamiento.']);
        }
        if (isset($datos['realizada_en'])) {
            $valido = CarbonImmutable::parse($datos['realizada_en'])->lt($fin);
        } else {
            $valido = $datos['fecha_realizacion'] < $fin->setTimezone('Europe/Madrid')->toDateString();
        }
        if (! $valido) {
            throw ValidationException::withMessages(['realizada_en' => 'Indica un instante de realización anterior al fin de vigencia del tratamiento.']);
        }
    }

    private function cultivos(Tratamiento $tratamiento, bool $bloquear = false): array
    {
        $query = DB::table('cultivo_tratamiento')->where('tratamiento_id', $tratamiento->id)->orderBy('cultivo_id');
        if ($bloquear) {
            $query->sharedLock();
        }

        return $query->pluck('cultivo_id')->all();
    }

    private function sectores(array $parcelas, array $cultivos, int $tipoId, bool $bloquear = false): array
    {
        $query = Sector::whereIn('parcela_id', $parcelas)->orderBy('id');
        if ($bloquear) {
            $query->lockForUpdate();
        }
        $sectores = $query->get(['id', 'parcela_id', 'numero_sector', 'activo']);
        $consulta = DB::table('cultivo_sector')->whereIn('sector_id', $sectores->modelKeys())->orderBy('sector_id')->orderBy('cultivo_id');
        if ($bloquear) {
            $consulta->sharedLock();
        }
        $plantaciones = $consulta->get(['sector_id', 'cultivo_id'])->groupBy('sector_id');
        $consultaCultivos = Cultivo::whereKey($plantaciones->flatten(1)->pluck('cultivo_id')->unique()->all())->orderBy('id');
        if ($bloquear) {
            $consultaCultivos->sharedLock();
        }
        $variedades = $consultaCultivos->get(['id', 'nombre', 'tipo_id'])->keyBy('id');
        $territorio = [];
        foreach ($sectores as $sector) {
            $plantado = $plantaciones->get($sector->id, collect())->pluck('cultivo_id')->all();
            $variedad = count($plantado) === 1 ? ($variedades[$plantado[0]] ?? null) : null;
            $territorio[$sector->parcela_id][] = [
                'id' => $sector->id, 'numero_sector' => $sector->numero_sector, 'plantado' => $plantado !== [],
                'compatible' => $sector->activo && $variedad !== null && (int) $variedad->tipo_id === $tipoId
                    && in_array($variedad->id, $cultivos, true),
                'cultivo_id' => $variedad?->id, 'cultivo_nombre' => $variedad?->nombre,
            ];
        }

        return $territorio;
    }

    private function validarTerritorio(string $cobertura, array $elegidos, array $sectores, int $indice): void
    {
        $ids = array_column($sectores, 'id');
        $compatibles = array_column(array_filter($sectores, fn ($sector) => $sector['compatible']), 'id');
        if (array_diff($elegidos, $ids) !== [] || ($cobertura === 'completa') !== (count($elegidos) === count($sectores))) {
            throw ValidationException::withMessages([
                "parcelas.$indice.sectores_ids" => 'Los sectores deben pertenecer a la parcela y corresponder a la cobertura indicada.',
            ]);
        }
        if (array_diff($elegidos, $compatibles) !== []) {
            throw ValidationException::withMessages([
                "parcelas.$indice.sectores_ids" => 'Cada sector debe tener actualmente un cultivo compatible con el tratamiento.',
            ]);
        }
    }
}
