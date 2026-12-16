<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Prepara el acceso a la fotografía v2 en un entorno local o de pruebas aislado.
 * Lee la contraseña desde un archivo privado indicado por INVENTORY_DEMO_PASSWORD_FILE.
 */
class InventarioDemoAccesoSeeder extends Seeder
{
    public function run(): void
    {
        $local = app()->environment('local') && config('database.connections.mysql.host') === 'db'
            && config('database.connections.mysql.database') === 'fitosanitarios_dev';
        $aislado = app()->environment('testing') && config('database.connections.mysql.host') === 'fitosanitarios-43-db'
            && config('database.connections.mysql.database') === 'fitosanitarios_43_test';
        if (config('database.default') !== 'mysql' || (! $local && ! $aislado)) {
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

        });
    }
}
