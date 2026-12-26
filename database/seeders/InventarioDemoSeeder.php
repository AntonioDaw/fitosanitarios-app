<?php

namespace Database\Seeders;

use App\Enums\CoberturaParcela;
use App\Enums\EstadoAplicacionInventario;
use App\Enums\ModalidadAnulacion;
use App\Enums\SeveridadIncidencia;
use App\Enums\TipoOperacionInventario;
use App\Enums\UnidadBaseInventario;
use App\Models\Adquisicion;
use App\Models\AplicacionInventario;
use App\Models\AplicacionInventarioConsumo;
use App\Models\Cultivo;
use App\Models\IncidenciaInventario;
use App\Models\LoteInventario;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\Parcela;
use App\Models\PartidaInventario;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class InventarioDemoSeeder extends Seeder
{
    /**
     * Crea una fotografía sintética reconciliada. Las cifras explícitas separan
     * los datos de prueba de las acciones de negocio que se desarrollarán después.
     */
    public function run(): void
    {
        if (! app()->environment('testing', 'local')) {
            throw new LogicException('El seeder de inventario se reserva para pruebas y demostración local.');
        }

        DB::transaction(function (): void {
            $adminEmail = 'admin-inventario@example.test';
            if (User::where('email', $adminEmail)->exists()) {
                throw new LogicException('La demostración ya existe. Use una base descartable nueva.');
            }

            $admin = User::create([
                'name' => 'Administrador sintético', 'email' => $adminEmail, 'password' => Str::random(48), 'role' => 'admin',
            ]);
            $worker = User::create([
                'name' => 'Trabajador sintético', 'email' => 'campo-inventario@example.test',
                'password' => Str::random(48), 'role' => 'user',
            ]);
            $today = CarbonImmutable::today('Europe/Madrid')->setHour(10);
            $liquid = Producto::create([
                'nombre' => 'Producto líquido sintético', 'sustancia_activa' => 'Material de prueba',
                'presentacion' => 'liquido', 'unidad_base' => UnidadBaseInventario::Litros, 'stock_minimo' => '10.000000',
            ]);
            $solid = Producto::create([
                'nombre' => 'Producto sólido sintético', 'sustancia_activa' => 'Material de prueba',
                'presentacion' => 'grano', 'unidad_base' => UnidadBaseInventario::Kilogramos, 'stock_minimo' => '5.000000',
            ]);
            $providerA = $this->provider('A', 'SINTETICO-001');
            $providerB = $this->provider('B', 'SINTETICO-002');
            $lot = $liquid->lotesInventario()->create(['numero_fabricacion' => 'DEMO-LIQ-A', 'caduca_el' => $today->addMonths(3)]);
            $expired = $liquid->lotesInventario()->create(['numero_fabricacion' => 'DEMO-LIQ-VENCIDO', 'caduca_el' => $today->subDay()]);
            $solidLot = $solid->lotesInventario()->create(['numero_fabricacion' => 'DEMO-SOL-A']);
            $first = $this->receive($lot, $providerA, $admin, $today->subDays(12), '4.000000', '20.00');
            $second = $this->receive($lot, $providerB, $admin, $today->subDays(11), '8.000000', '64.00');
            $this->receive($expired, $providerA, $admin, $today->subDays(11), '2.000000', '14.00');
            $solidStock = $this->receive($solidLot, $providerB, $admin, $today->subDays(12), '9.000000', '36.00');

            $type = Tipo::create(['nombre' => 'Tipo de cultivo sintético', 'icono' => 'default.png']);
            $treatment = Tratamiento::create([
                'tipo_id' => $type->id, 'descripcion' => 'Tratamiento sintético versionado', 'estado' => 1,
            ]);
            $versionDay = $today->subDays(10);
            $version1 = $this->recipe($treatment, $admin, 1, $versionDay->setHour(8), [$liquid, $solid], ['2.000000', '1.000000']);
            $version2 = $this->recipe($treatment, $admin, 2, $versionDay->setHour(15), [$liquid, $solid], ['3.000000', '2.000000']);
            $plotA = $this->plot('Parcela sintética A', 901);
            $plotB = $this->plot('Parcela sintética B', 902);
            $crop = Cultivo::create(['nombre' => 'Cultivo sintético v2', 'tipo_id' => $type->id]);
            $treatment->cultivos()->attach($crop->id);
            foreach ([$plotA, $plotB] as $plot) {
                foreach ($plot->sectors as $sector) {
                    $sector->cultivos()->attach($crop->id);
                }
            }

            $approved = $this->application($version1, $worker, $versionDay, $today->subDays(9), [
                [$plotA, CoberturaParcela::Completa, '1000.000000', ['2.000000', '1.000000']],
                [$plotB, CoberturaParcela::Parcial, '1500.000000', ['3.000000', '1.500000']],
            ]);
            [$aLiquid, $aSolid, $bLiquid, $bSolid] = $approved->consumos()->orderBy('id')->get()->all();
            $approval = $this->operation($admin, TipoOperacionInventario::Aprobacion, $today->subDays(8), 'Aprobación de demostración', $approved);
            $this->movement($approval, $first, '-2.000000', '-10.00', $aLiquid);
            $this->movement($approval, $first, '-2.000000', '-10.00', $bLiquid);
            $this->movement($approval, $second, '-1.000000', '-8.00', $bLiquid);
            $this->movement($approval, $solidStock, '-1.000000', '-4.00', $aSolid);
            $this->movement($approval, $solidStock, '-1.500000', '-6.00', $bSolid);
            $approved->update(['estado_flujo' => EstadoAplicacionInventario::Aprobada]);

            $annulled = $this->application($version2, $worker, $today->subDays(7), $today->subDays(6), [
                [$plotA, CoberturaParcela::Parcial, '500.000000', ['1.500000', '1.000000']],
            ]);
            [$annulledLiquid, $annulledSolid] = $annulled->consumos()->orderBy('id')->get()->all();
            $secondApproval = $this->operation($admin, TipoOperacionInventario::Aprobacion, $today->subDays(5), 'Aprobación de demostración', $annulled);
            $liquidDebit = $this->movement($secondApproval, $second, '-1.500000', '-12.00', $annulledLiquid);
            $solidDebit = $this->movement($secondApproval, $solidStock, '-1.000000', '-4.00', $annulledSolid);
            $annulled->update(['estado_flujo' => EstadoAplicacionInventario::Aprobada]);
            $reversal = $this->operation($admin, TipoOperacionInventario::Anulacion, $today->subDays(4), 'Reintegro de demostración', $annulled);
            $this->movement($reversal, $second, '1.500000', '12.00', $annulledLiquid, $liquidDebit);
            $this->movement($reversal, $solidStock, '1.000000', '4.00', $annulledSolid, $solidDebit);
            $annulled->update(['estado_flujo' => EstadoAplicacionInventario::Anulada]);

            $first->update(['cantidad_disponible' => '0.000000', 'valor_disponible' => '0.00']);
            $second->update(['cantidad_disponible' => '7.000000', 'valor_disponible' => '56.00']);
            $solidStock->update(['cantidad_disponible' => '6.500000', 'valor_disponible' => '26.00']);
            $this->positiveAdjustment($solidLot, $admin, $today->subDays(3), '0.250000', '1.00', $solidStock->adquisicion);
            $this->positiveAdjustment($solidLot, $admin, $today->subDays(2), '0.125000', '0.75', null, '6.000000');

            $this->application($version2, $worker, $today->subDays(7)->setHour(14), $today->subDay(), [
                [$plotA, CoberturaParcela::Completa, '1000.000000', ['3.000000', '2.000000']],
                [$plotB, CoberturaParcela::Parcial, '1500.000000', ['4.500000', '3.000000']],
            ]);

            foreach ([[$liquid, SeveridadIncidencia::Prioritaria], [$solid, SeveridadIncidencia::Aviso]] as [$product, $severity]) {
                $incident = IncidenciaInventario::create(['producto_id' => $product->id, 'severidad' => $severity]);
                foreach (['database', 'mail'] as $channel) {
                    $incident->entregas()->create([
                        'destinatario_id' => $admin->id, 'evento' => 'apertura', 'canal' => $channel,
                    ]);
                }
            }
        });
    }

    private function provider(string $label, string $nif): Proveedor
    {
        return Proveedor::create([
            'nombre' => "Proveedor sintético {$label}", 'nif' => $nif, 'direccion' => 'Dirección ficticia',
            'telefono' => '000000000', 'email' => "proveedor-{$label}@example.test", 'contacto' => 'Contacto sintético',
        ]);
    }

    private function plot(string $name, int $number): Parcela
    {
        $plot = Parcela::create(['nombre' => $name, 'numero_parcela' => $number, 'area' => 1]);
        $plot->sectors()->createMany([['numero_sector' => 1], ['numero_sector' => 2]]);

        return $plot;
    }

    private function recipe(Tratamiento $treatment, User $actor, int $number, CarbonImmutable $from, array $products, array $doses): TratamientoVersion
    {
        $version = $treatment->versionesInventario()->create([
            'actor_id' => $actor->id, 'numero' => $number, 'vigente_desde' => $from->utc(), 'creada_en' => $from->utc(),
        ]);
        foreach ($products as $index => $product) {
            $version->productos()->create([
                'producto_id' => $product->id, 'nombre_producto' => $product->nombre,
                'unidad_base' => $product->unidad_base, 'dosis_por_litro' => $doses[$index],
            ]);
        }

        return $version;
    }

    private function application(TratamientoVersion $version, User $author, CarbonImmutable $performed, CarbonImmutable $registered, array $plots): AplicacionInventario
    {
        $application = new AplicacionInventario([
            'tratamiento_id' => $version->tratamiento_id, 'version_id' => $version->id, 'autor_id' => $author->id,
            'fecha_realizacion' => $performed->toDateString(), 'realizada_en' => $performed->utc(),
        ]);
        $application->forceFill(['registrada_en' => $registered->utc()])->save();
        $lines = $version->productos()->orderBy('id')->get()->map(fn ($line) => $application->productos()->create([
            'version_id' => $version->id, 'producto_id' => $line->producto_id, 'nombre_producto' => $line->nombre_producto,
            'unidad_base' => $line->unidad_base, 'dosis_por_litro' => $line->dosis_por_litro,
        ]));

        foreach ($plots as [$plot, $coverage, $water, $quantities]) {
            $applicationPlot = $application->parcelas()->create([
                'parcela_id' => $plot->id, 'cobertura' => $coverage, 'litros_agua' => $water,
            ]);
            $sectors = $plot->sectors()->orderBy('id')->get();
            foreach ($coverage === CoberturaParcela::Completa ? $sectors : $sectors->take(1) as $sector) {
                $crop = $sector->cultivos()->sole();
                $applicationPlot->sectores()->create([
                    'parcela_id' => $plot->id, 'sector_id' => $sector->id,
                    'cultivo_id_registrado' => $crop->id, 'cultivo_nombre_registrado' => $crop->nombre,
                ]);
            }
            foreach ($lines as $index => $line) {
                $applicationPlot->consumos()->create([
                    'aplicacion_id' => $application->id, 'aplicacion_producto_id' => $line->id,
                    'producto_id' => $line->producto_id, 'cantidad' => $quantities[$index],
                ]);
            }
        }

        return $application;
    }

    private function receive(LoteInventario $lot, Proveedor $provider, User $actor, CarbonImmutable $date, string $quantity, string $value): PartidaInventario
    {
        $origin = $this->operation($actor, TipoOperacionInventario::Adquisicion, $date, 'Recepción sintética');
        $receipt = $lot->adquisiciones()->create([
            'operacion_id' => $origin->id, 'proveedor_id' => $provider->id, 'cantidad' => $quantity,
            'precio_total' => $value, 'moneda' => 'EUR', 'fecha_adquisicion' => $date->toDateString(),
        ]);

        return $this->initialStock($lot, $origin, $date, $quantity, $value, $receipt);
    }

    private function positiveAdjustment(LoteInventario $lot, User $actor, CarbonImmutable $date, string $quantity, string $value, ?Adquisicion $receipt, ?string $unitCost = null): void
    {
        $origin = $this->operation($actor, TipoOperacionInventario::Ajuste, $date, 'Ajuste sintético por recuento');
        $this->initialStock($lot, $origin, $date, $quantity, $value, $receipt, $unitCost);
    }

    private function initialStock(LoteInventario $lot, OperacionInventario $origin, CarbonImmutable $date, string $quantity, string $value, ?Adquisicion $receipt, ?string $unitCost = null): PartidaInventario
    {
        $part = $lot->partidas()->create([
            'producto_id' => $lot->producto_id, 'adquisicion_id' => $receipt?->id, 'operacion_origen_id' => $origin->id,
            'fecha_fifo' => $receipt?->fecha_adquisicion?->toDateString() ?? $date->toDateString(),
            'moneda' => $receipt->moneda ?? 'EUR', 'cantidad_disponible' => $quantity, 'valor_disponible' => $value,
            'coste_unitario_indicado' => $unitCost,
        ]);
        $this->movement($origin, $part, $quantity, $value);

        return $part;
    }

    private function operation(User $actor, TipoOperacionInventario $type, CarbonImmutable $date, string $reason, ?AplicacionInventario $application = null): OperacionInventario
    {
        return OperacionInventario::create([
            'tipo' => $type, 'actor_id' => $actor->id, 'ocurrida_en' => $date->utc(),
            'motivo' => $reason, 'aplicacion_id' => $application?->id,
            'modalidad' => $type === TipoOperacionInventario::Anulacion ? ModalidadAnulacion::ConReintegro : null,
        ]);
    }

    private function movement(OperacionInventario $origin, PartidaInventario $part, string $quantity, string $value, ?AplicacionInventarioConsumo $consumption = null, ?MovimientoInventario $original = null): MovimientoInventario
    {
        return $origin->movimientos()->create([
            'partida_id' => $part->id, 'producto_id' => $part->producto_id, 'aplicacion_id' => $consumption?->aplicacion_id,
            'consumo_id' => $consumption?->id, 'movimiento_revertido_id' => $original?->id,
            'cantidad_delta' => $quantity, 'valor_delta' => $value,
        ]);
    }
}
