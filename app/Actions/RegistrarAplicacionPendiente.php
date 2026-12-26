<?php

namespace App\Actions;

use App\Models\AplicacionInventario;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class RegistrarAplicacionPendiente
{
    public function __construct(
        private ActualizarIncidenciasInventario $incidencias,
        private PrepararAplicacionInventario $preparador,
    ) {}

    /** Persiste los consumos calculados bajo bloqueo sin descontar existencias. */
    public function __invoke(array $datos, User $autor): AplicacionInventario
    {
        return DB::transaction(function () use ($datos, $autor) {
            $resumen = $this->preparador->preparar($datos, $autor, bloquear: true);
            if (isset($datos['huella_previsualizacion']) && ! hash_equals($resumen['huella_previsualizacion'], $datos['huella_previsualizacion'])) {
                throw new HttpResponseException(response()->json([
                    'code' => 'PREVISUALIZACION_DESACTUALIZADA',
                    'message' => 'La aplicación cambió. Vuelve a previsualizarla antes de registrar.',
                ], 409));
            }

            $aplicacion = AplicacionInventario::create([
                'tratamiento_id' => $resumen['tratamiento_id'], 'version_id' => $resumen['version_id'], 'autor_id' => $autor->id,
                'fecha_realizacion' => $resumen['fecha_realizacion'], 'observaciones' => $resumen['observaciones'],
                'realizada_en' => $resumen['realizada_en'] === null ? null : CarbonImmutable::parse($resumen['realizada_en']),
            ]);
            $lineas = $aplicacion->productos()->createMany(array_map(fn ($linea) => [
                'version_id' => $resumen['version_id'], 'producto_id' => $linea['producto_id'], 'nombre_producto' => $linea['nombre'],
                'unidad_base' => $linea['unidad_base'], 'dosis_por_litro' => $linea['dosis_por_litro'],
            ], $resumen['productos']))->keyBy('producto_id');

            foreach ($resumen['parcelas'] as $entrada) {
                $parcela = $aplicacion->parcelas()->create([
                    'parcela_id' => $entrada['parcela_id'], 'cobertura' => $entrada['cobertura'], 'litros_agua' => $entrada['litros_agua'],
                ]);
                $parcela->sectores()->createMany(array_map(fn ($variedad) => [
                    'parcela_id' => $parcela->parcela_id, 'sector_id' => $variedad['sector_id'],
                    'cultivo_id_registrado' => $variedad['cultivo_id'],
                    'cultivo_nombre_registrado' => $variedad['nombre'],
                ], $entrada['variedades_por_sector']));
                $parcela->consumos()->createMany(array_map(fn ($consumo) => $consumo + [
                    'aplicacion_id' => $aplicacion->id, 'aplicacion_producto_id' => $lineas[$consumo['producto_id']]->id,
                ], $entrada['consumos']));
            }

            ($this->incidencias)($lineas->keys()->all());

            return $aplicacion->refresh();
        }, attempts: 3);
    }
}
