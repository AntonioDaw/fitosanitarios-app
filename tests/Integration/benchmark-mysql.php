<?php

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\JWTGuard;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->instance('request', Request::create('http://localhost'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
set_exception_handler(function (Throwable $exception): never {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
});

if (! $app->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getConfig('host') !== 'fitosanitarios-43-db'
    || DB::connection()->getDatabaseName() !== 'fitosanitarios_43_test'
    || DB::table('users')->exists()) {
    throw new LogicException('El benchmark requiere el MySQL descartable vacío de run-mysql.ps1.');
}

Carbon::setTestNow('2026-12-14 12:00:00');
$admin = User::create(['name' => 'Benchmark', 'email' => 'benchmark@example.test', 'password' => 'fixture', 'role' => 'admin']);
$guard = auth('api');
if (! $guard instanceof JWTGuard) {
    throw new LogicException('El benchmark requiere el guard JWT.');
}
$token = $guard->login($admin);

DB::transaction(function () use ($admin): void {
    DB::table('tipos')->insert(['id' => 1, 'nombre' => 'Tipo de prueba', 'icono' => 'prueba.png']);
    foreach (range(1, 6) as $id) {
        DB::table('proveedors')->insert([
            'id' => $id, 'nombre' => "Proveedor {$id}", 'nif' => "0000000{$id}T",
            'direccion' => 'Calle Prueba', 'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
    }
    $units = [];
    foreach (range(1, 24) as $product) {
        DB::table('productos')->insert(['id' => $product, 'nombre' => "Producto {$product}", 'sustancia_activa' => 'Prueba']);
        foreach (range(1, 25) as $offset) {
            $id = ($product - 1) * 25 + $offset;
            $units[] = [
                'id' => $id, 'producto_id' => $product, 'proveedor_id' => 1 + $product % 6,
                'estado' => $offset % 3, 'codigo_interno' => "FIXTURE-{$id}", 'created_at' => now(),
            ];
        }
    }
    DB::table('unidad_productos')->insert($units);
    foreach (range(1, 120) as $id) {
        DB::table('cultivos')->insert(['id' => $id, 'nombre' => "Cultivo {$id}", 'tipo_id' => 1]);
    }
    foreach (range(1, 120) as $id) {
        $sector = 2 * $id - 1;
        $product = 1 + ($id - 1) % 24;
        DB::table('parcelas')->insert(['id' => $id, 'nombre' => "Parcela {$id}", 'numero_parcela' => $id, 'area' => 10]);
        DB::table('sectors')->insert([
            ['id' => $sector, 'parcela_id' => $id, 'numero_sector' => 1],
            ['id' => $sector + 1, 'parcela_id' => $id, 'numero_sector' => 2],
        ]);
        DB::table('cultivo_sector')->insert(['cultivo_id' => $id, 'sector_id' => $sector]);
        DB::table('tratamientos')->insert([
            'id' => $id, 'tipo_id' => 1, 'descripcion' => "Tratamiento {$id}", 'estado' => $id % 3, 'created_at' => now(),
        ]);
        foreach (range(0, 2) as $offset) {
            DB::table('producto_tratamiento')->insert([
                'tratamiento_id' => $id, 'producto_id' => 1 + ($product - 1 + $offset) % 24,
                'cantidad_por_100_litros' => '1.25',
            ]);
        }
        DB::table('cultivo_tratamiento')->insert([
            ['tratamiento_id' => $id, 'cultivo_id' => $id],
            ['tratamiento_id' => $id, 'cultivo_id' => 1 + $id % 120],
        ]);
        DB::table('aplicacions')->insert([
            'id' => $id, 'user_id' => $admin->id, 'tratamiento_id' => $id, 'litros' => '500.50', 'created_at' => now(),
        ]);
        DB::table('aplicacion_sector')->insert([
            ['aplicacion_id' => $id, 'sector_id' => $sector, 'litros_aplicados' => '250.25'],
            ['aplicacion_id' => $id, 'sector_id' => $sector + 1, 'litros_aplicados' => '250.25'],
        ]);
        DB::table('aplicacion_unidad_producto')->insert([
            ['aplicacion_id' => $id, 'unidad_producto_id' => ($product - 1) * 25 + 2],
            ['aplicacion_id' => $id, 'unidad_producto_id' => ($product - 1) * 25 + 3],
        ]);
    }
});

$run = function (string $uri, ?array $payload = null) use ($app, $kernel, $token): array {
    $app['auth']->forgetGuards();
    $request = Request::create($uri, $payload === null ? 'GET' : 'POST', server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}",
    ], content: json_encode($payload, JSON_THROW_ON_ERROR));
    DB::flushQueryLog();
    DB::enableQueryLog();
    $start = hrtime(true);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $ms = (hrtime(true) - $start) / 1e6;
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    $expected = $payload === null ? 200 : 201;
    if ($response->getStatusCode() !== $expected) {
        throw new RuntimeException("Respuesta inesperada para {$uri}: ".$response->getStatusCode());
    }
    $body = $response->getContent();

    return ['queries' => $queries, 'ms' => $ms, 'bytes' => strlen($body), 'sha256' => hash('sha256', $body)];
};

$measure = function (string $uri, ?array $payload = null) use ($run): void {
    $samples = [$run($uri, $payload), $run($uri, $payload), $run($uri, $payload)];
    usort($samples, fn (array $a, array $b) => $a['ms'] <=> $b['ms']);
    $median = $samples[1];
    $median['ms'] = round($median['ms'], 2);
    $median['max_ms'] = round($samples[2]['ms'], 2);
    echo json_encode(['uri' => $uri, 'cantidad' => $payload['cantidad'] ?? null] + $median, JSON_THROW_ON_ERROR).PHP_EOL;
};

$run('/api/cultivos?per_page=1');
foreach (['cultivos', 'parcelas', 'sectores', 'unidadproductos', 'tratamientos', 'aplicaciones'] as $list) {
    foreach ([10, 50, 100] as $perPage) {
        $measure("/api/{$list}?per_page={$perPage}");
    }
}
foreach ([
    '/api/cultivos?search=1&sort_by=nombre&sort_dir=desc', '/api/parcelas?search=2',
    '/api/sectores/tipo?tipo_id=1', '/api/sectores/vacios', '/api/tratamientos/tipo/1?search=1',
    '/api/tratamientos/form', '/api/unidadproductos?per_page=10&page=50',
] as $uri) {
    $measure($uri);
}

foreach ([50, 100, 250, 500, 1000] as $index => $cantidad) {
    $measure('/api/unidadproductos/lote', ['cantidad' => $cantidad, 'producto_id' => 1, 'proveedor_id' => $index + 1]);
}

$plans = [
    'cultivo por nombre' => "select * from cultivos where nombre like '%1%' order by nombre desc limit 10",
    'parcela y sectores' => "select * from parcelas where (nombre like '%2%' or numero_parcela like '%2%')
        or (select count(*) from sectors where parcelas.id = sectors.parcela_id) = 2 order by id limit 10",
    'tratamientos por tipo' => "select * from tratamientos where tipo_id = 1 and descripcion like '%1%' order by id",
    'inventario página 50' => 'select * from unidad_productos limit 10 offset 490',
    'correlativo' => "select codigo_interno from unidad_productos where codigo_interno like 'UP-5-1-20261214-%'
        order by length(codigo_interno) desc, codigo_interno desc limit 1",
];
foreach ($plans as $label => $sql) {
    $plan = DB::select("EXPLAIN {$sql}");
    echo json_encode(['plan' => $label, 'rows' => $plan], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
}
