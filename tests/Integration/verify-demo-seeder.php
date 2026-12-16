<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || DB::getDriverName() !== 'mysql'
    || config('database.connections.mysql.host') !== 'fitosanitarios-43-db'
    || config('database.connections.mysql.database') !== 'fitosanitarios_43_test') {
    throw new LogicException('La verificación del demo exige MySQL temporal aislado.');
}

$path = getenv('INVENTORY_DEMO_PASSWORD_FILE');
$password = is_string($path) && is_file($path) ? trim((string) file_get_contents($path)) : '';
if (strlen($password) < 20) {
    throw new LogicException('Falta el secreto privado de prueba.');
}

foreach (['admin-inventario@example.test' => 'admin', 'campo-inventario@example.test' => 'user'] as $email => $role) {
    $account = User::where('email', $email)->sole();
    if ($account->role !== $role || ! Hash::check($password, $account->password)) {
        throw new LogicException("El acceso de {$role} no es funcional.");
    }
}

foreach (['unidad_productos', 'producto_tratamiento', 'aplicacions', 'aplicacion_sector', 'aplicacion_unidad_producto'] as $table) {
    if (Schema::hasTable($table)) {
        throw new LogicException("Permanece la tabla legada {$table}.");
    }
}

$counts = [
    DB::table('adquisiciones')->count(), DB::table('partidas_inventario')->count(),
    DB::table('movimientos_inventario')->count(), DB::table('tratamiento_versiones')->count(),
    DB::table('aplicaciones_inventario')->count(), DB::table('incidencias_inventario')->count(),
    DB::table('cultivo_tratamiento')->count(), DB::table('cultivo_sector')->count(),
];
if ($counts !== [4, 6, 15, 2, 3, 2, 1, 4]) {
    throw new LogicException('La fotografía v2 no coincide con los datos esperados: '.implode(',', $counts));
}

echo 'DatabaseSeeder v2 y acceso de ambos roles verificados; adquisiciones, partidas, movimientos, recetas, aplicaciones, incidencias, cultivo y sectores: '.implode(',', $counts).PHP_EOL;
