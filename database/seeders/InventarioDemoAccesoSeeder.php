<?php

namespace Database\Seeders;

use App\Models\Cultivo;
use App\Models\Sector;
use App\Models\Tratamiento;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Completa la fotografía v2 con acceso y cultivos para un entorno local de demostración.
 * Lee la contraseña desde un archivo privado indicado por INVENTORY_DEMO_PASSWORD_FILE.
 */
class InventarioDemoAccesoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') || config('database.default') !== 'mysql'
            || config('database.connections.mysql.host') !== 'db'
            || config('database.connections.mysql.database') !== 'fitosanitarios_dev') {
            throw new LogicException('El acceso de demostración exige el MySQL local del proyecto.');
        }

        $ruta = getenv('INVENTORY_DEMO_PASSWORD_FILE');
        if (! is_string($ruta) || ! is_file($ruta)) {
            throw new LogicException('Indica un archivo privado de contraseña para la demostración.');
        }
        $password = trim((string) file_get_contents($ruta));
        if (strlen($password) < 20) {
            throw new LogicException('La contraseña de demostración debe tener al menos 20 caracteres.');
        }

        DB::transaction(function () use ($password): void {
            $usuarios = User::whereIn('email', [
                'admin-inventario@example.test', 'campo-inventario@example.test',
            ])->get();
            if ($usuarios->count() !== 2) {
                throw new LogicException('Ejecuta antes InventarioDemoSeeder en una base nueva.');
            }
            foreach ($usuarios as $usuario) {
                $usuario->password = $password;
                $usuario->saveOrFail();
            }

            $tratamiento = Tratamiento::whereHas('versionesInventario')->firstOrFail();
            $cultivo = Cultivo::firstOrCreate(
                ['nombre' => 'Cultivo sintético v2'],
                ['tipo_id' => $tratamiento->tipo_id],
            );
            $tratamiento->cultivos()->syncWithoutDetaching([$cultivo->id]);
            foreach (Sector::all() as $sector) {
                $sector->cultivos()->syncWithoutDetaching([$cultivo->id]);
            }
        });
    }
}
