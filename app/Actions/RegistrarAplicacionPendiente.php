<?php

namespace App\Actions;

use App\Models\AplicacionInventario;
use App\Models\Producto;
use App\Models\Sector;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegistrarAplicacionPendiente
{
    public function __construct(private ActualizarIncidenciasInventario $incidencias) {}

    /** Registra la receta y la demanda de la aplicación sin modificar existencias ni partidas. */
    public function __invoke(array $datos, User $autor): AplicacionInventario
    {
        return DB::transaction(function () use ($datos, $autor) {
            $tratamiento = Tratamiento::whereHas('versionesInventario')->sharedLock()->findOrFail($datos['tratamiento_id']);
            $this->validarFin($tratamiento, $datos);
            $version = $this->version($tratamiento, $datos);
            $receta = $version->productos()->orderBy('producto_id')->get();
            if ($receta->isEmpty()) {
                throw ValidationException::withMessages(['version_id' => 'La versión no tiene una receta completa.']);
            }
            if ($receta->count() * count($datos['parcelas']) > 1000) {
                throw ValidationException::withMessages(['parcelas' => 'Una aplicación admite hasta 1.000 combinaciones de parcela y producto.']);
            }
            $productos = $receta->pluck('producto_id')->all();
            Producto::whereKey($productos)->orderBy('id')->lockForUpdate()->get(['id']);
            $this->validarTerritorio($tratamiento, $datos['parcelas']);

            $aplicacion = AplicacionInventario::create([
                'tratamiento_id' => $tratamiento->id, 'version_id' => $version->id, 'autor_id' => $autor->id,
                'fecha_realizacion' => $datos['fecha_realizacion'], 'observaciones' => $datos['observaciones'] ?? null,
                'realizada_en' => isset($datos['realizada_en']) ? CarbonImmutable::parse($datos['realizada_en'])->utc() : null,
            ]);
            $lineas = $aplicacion->productos()->createMany($receta->map(fn ($linea) => [
                'version_id' => $version->id, 'producto_id' => $linea->producto_id, 'nombre_producto' => $linea->nombre_producto,
                'unidad_base' => $linea->unidad_base, 'dosis_por_litro' => $linea->dosis_por_litro,
            ])->all());

            foreach ($datos['parcelas'] as $indice => $entrada) {
                $parcela = $aplicacion->parcelas()->create([
                    'parcela_id' => $entrada['parcela_id'], 'cobertura' => $entrada['cobertura'], 'litros_agua' => $entrada['litros_agua'],
                ]);
                $parcela->sectores()->createMany(array_map(fn ($sector) => [
                    'parcela_id' => $parcela->parcela_id, 'sector_id' => $sector,
                ], $entrada['sectores_ids']));
                $parcela->consumos()->createMany($lineas->map(function ($linea) use ($entrada, $aplicacion, $indice): array {
                    $cantidad = BigDecimal::of($entrada['litros_agua'])->multipliedBy($linea->dosis_por_litro)
                        ->dividedBy('1000', 6, RoundingMode::HALF_UP);
                    if ($cantidad->isZero() || $cantidad->compareTo('999999999999.999999') > 0) {
                        throw ValidationException::withMessages(["parcelas.$indice.litros_agua" => 'El consumo queda fuera del rango decimal admitido.']);
                    }

                    return [
                        'aplicacion_id' => $aplicacion->id, 'aplicacion_producto_id' => $linea->id,
                        'producto_id' => $linea->producto_id, 'cantidad' => (string) $cantidad,
                    ];
                })->all());
            }

            ($this->incidencias)($productos);

            return $aplicacion->refresh();
        }, attempts: 3);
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

    private function validarTerritorio(Tratamiento $tratamiento, array $parcelas): void
    {
        $cultivos = $tratamiento->cultivos()->pluck('cultivos.id');
        $sectoresPorParcela = Sector::whereIn('parcela_id', array_column($parcelas, 'parcela_id'))
            ->select('id', 'parcela_id')
            ->withExists(['cultivos as cultivo_compatible' => fn ($query) => $query->whereIn('cultivos.id', $cultivos)])
            ->orderBy('id')->sharedLock()->get()->groupBy('parcela_id');

        foreach ($parcelas as $indice => $parcela) {
            $sectores = $sectoresPorParcela->get((int) $parcela['parcela_id'], collect());
            $elegidos = array_map('intval', $parcela['sectores_ids']);
            $sectorIds = $sectores->pluck('id')->all();
            $compatibles = $sectores->where('cultivo_compatible', true)->pluck('id')->all();
            $completa = $parcela['cobertura'] === 'completa';
            if (array_diff($elegidos, $sectorIds) !== [] || ($completa && count($elegidos) !== $sectores->count())
                || (! $completa && count($elegidos) === $sectores->count())) {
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
}
