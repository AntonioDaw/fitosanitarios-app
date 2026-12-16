<?php

use App\Http\Controllers\AplicacionController;
use App\Http\Controllers\AplicacionInventarioController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CaducidadLoteController;
use App\Http\Controllers\CultivoController;
use App\Http\Controllers\IncidenciaInventarioController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\ParcelaController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProductoInventarioController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\SectorController;
use App\Http\Controllers\TipoController;
use App\Http\Controllers\TratamientoController;
use App\Http\Controllers\TratamientoInventarioController;
use App\Http\Controllers\UnidadProductoController;
use App\Http\Controllers\UsuarioController;
use App\Http\Middleware\CuentaActiva;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login']);
Route::prefix('v2')->middleware(['auth:api', CuentaActiva::class])->name('inventario.')->group(function () {
    Route::get('tratamientos', [TratamientoInventarioController::class, 'index'])->name('tratamientos');
    Route::get('tratamientos/{id}', [TratamientoInventarioController::class, 'show'])->whereNumber('id');
    Route::get('tratamientos/{id}/versiones', [TratamientoInventarioController::class, 'versiones'])->whereNumber('id')->name('versiones');
    Route::get('tratamientos/{id}/parcelas-elegibles', [AplicacionInventarioController::class, 'elegibilidad'])->whereNumber('id');
    Route::get('aplicaciones', [AplicacionInventarioController::class, 'index'])->name('aplicaciones');
    Route::get('aplicaciones/{aplicacion}', [AplicacionInventarioController::class, 'show'])->whereNumber('aplicacion');
    Route::post('aplicaciones/previsualizar', [AplicacionInventarioController::class, 'previsualizar']);
    Route::post('aplicaciones', [AplicacionInventarioController::class, 'store'])->name('aplicaciones.registrar');
    Route::post('aplicaciones/{aplicacion}/rechazar', [AplicacionInventarioController::class, 'rechazar'])->whereNumber('aplicacion');
    Route::get('aplicaciones/{aplicacion}/propuesta-consumo', [AplicacionInventarioController::class, 'propuesta'])->whereNumber('aplicacion');
    Route::post('aplicaciones/{aplicacion}/previsualizar-asignaciones', [AplicacionInventarioController::class, 'previsualizarAsignaciones'])
        ->whereNumber('aplicacion')->name('aplicaciones.previsualizar-asignaciones');
    Route::post('aplicaciones/{aplicacion}/aprobar', [AplicacionInventarioController::class, 'aprobar'])
        ->whereNumber('aplicacion')->name('aplicaciones.aprobar');
    Route::post('aplicaciones/{aplicacion}/anular', [AplicacionInventarioController::class, 'anular'])
        ->whereNumber('aplicacion')->name('aplicaciones.anular');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('tratamientos', [TratamientoInventarioController::class, 'store']);
        Route::patch('tratamientos/{id}', [TratamientoInventarioController::class, 'update'])->whereNumber('id');
        Route::put('tratamientos/{id}/receta', [TratamientoInventarioController::class, 'receta'])->whereNumber('id');
        Route::post('tratamientos/{id}/finalizar', [TratamientoInventarioController::class, 'finalizar'])->whereNumber('id');
    });
});
Route::prefix('v2/inventario')->middleware(['auth:api', CuentaActiva::class])->name('inventario.')->group(function () {
    Route::get('/', [InventarioController::class, 'productos'])->name('productos');
    Route::get('productos/{producto}/lotes', [InventarioController::class, 'lotes'])->whereNumber('producto')->name('lotes');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('productos', [ProductoInventarioController::class, 'store']);
        Route::patch('productos/{producto}/unidad-base', [ProductoInventarioController::class, 'unidad'])->whereNumber('producto');
        Route::get('lotes/{lote}/rectificaciones-caducidad', [CaducidadLoteController::class, 'index'])->whereNumber('lote');
        Route::patch('lotes/{lote}/caducidad', [CaducidadLoteController::class, 'update'])->whereNumber('lote');
        Route::get('lotes/{lote}/partidas', [InventarioController::class, 'partidas'])->whereNumber('lote')->name('partidas');
        Route::get('adquisiciones', [InventarioController::class, 'adquisiciones'])->name('adquisiciones');
        Route::post('adquisiciones', [InventarioController::class, 'store']);
        Route::get('movimientos', [InventarioController::class, 'movimientos'])->name('movimientos');
        Route::post('lotes/{lote}/ajustes', [InventarioController::class, 'ajustar'])->whereNumber('lote')->name('ajuste');
        Route::post('lotes/{lote}/baja', [InventarioController::class, 'bajaLote'])->whereNumber('lote')->name('baja.lote');
        Route::post('productos/{producto}/baja', [InventarioController::class, 'bajaProducto'])->whereNumber('producto')->name('baja.producto');
        Route::patch('productos/{producto}/stock-minimo', [InventarioController::class, 'minimo'])->whereNumber('producto')->name('minimo');
        Route::get('incidencias', [IncidenciaInventarioController::class, 'index']);
        Route::get('notificaciones', [IncidenciaInventarioController::class, 'notificaciones']);
        Route::get('notificaciones/no-leidas', [IncidenciaInventarioController::class, 'noLeidas']);
        Route::patch('notificaciones/leidas', [IncidenciaInventarioController::class, 'leerTodas']);
        Route::patch('notificaciones/{id}/leida', [IncidenciaInventarioController::class, 'leer'])->whereUuid('id');
    });
});
Route::middleware(['auth:api', CuentaActiva::class])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout'])->withoutMiddleware(CuentaActiva::class);
    Route::get('/tipos/{id}', [TipoController::class, 'show'])->whereNumber('id');
    Route::get('/tipos', [TipoController::class, 'index']);
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('/tipos', [TipoController::class, 'store']);
        Route::put('/tipos/{tipo}', [TipoController::class, 'update'])->whereNumber('tipo');
        Route::delete('/tipos/{id}', [TipoController::class, 'delete'])->whereNumber('id');
    });

    Route::get('/cultivos', [CultivoController::class, 'index'])->name('api.cultivos.index');
    Route::get('/cultivos/{id}', [CultivoController::class, 'show'])->whereNumber('id');
    Route::get('/tipos/{tipoId}/cultivos', [CultivoController::class, 'cultivosTipo']);
    Route::get('/listacultivos', [CultivoController::class, 'listaCultivos']);
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('/cultivos', [CultivoController::class, 'store']);
        Route::put('/cultivos/{cultivo}', [CultivoController::class, 'update'])->whereNumber('cultivo');
        Route::delete('/cultivos/{id}', [CultivoController::class, 'delete'])->whereNumber('id');
        Route::post('/cultivos/plantar/{cultivoId}', [CultivoController::class, 'plantarSector'])->whereNumber('cultivoId');

    });

    Route::get('/parcelas', [ParcelaController::class, 'index'])->name('api.parcelas.index');
    Route::get('/parcelas/{id}', [ParcelaController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('/parcelas', [ParcelaController::class, 'store']);
        Route::put('/parcelas/{parcela}', [ParcelaController::class, 'update'])->whereNumber('parcela');
        Route::delete('/parcelas/{id}', [ParcelaController::class, 'delete'])->whereNumber('id');
    });

    Route::get('/sectores', [SectorController::class, 'index']);
    Route::get('/sectores/vacios', [SectorController::class, 'sectoresSinCultivos']);
    Route::get('/sectores/tipo', [SectorController::class, 'sectoresCultivos']);
    Route::get('/sectores/{id}', [SectorController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('/sectores', [SectorController::class, 'store']);
        Route::put('/sectores/{sector}', [SectorController::class, 'update'])->whereNumber('sector');
        Route::delete('/sectores/{sector}', [SectorController::class, 'delete'])->whereNumber('sector');
    });
    Route::get('/sectores/cultivos/{nombre}', [SectorController::class, 'sectoresCultivos']);

    Route::get('/proveedores', [ProveedorController::class, 'index']);
    Route::get('/proveedores/{id}', [ProveedorController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('/proveedores', [ProveedorController::class, 'store']);
        Route::put('/proveedores/{proveedor}', [ProveedorController::class, 'update'])->whereNumber('proveedor')
            ->missing(fn () => response()->json(['status' => 'error', 'message' => 'Proveedor no encontrado'], 404));
        Route::delete('/proveedores/{id}', [ProveedorController::class, 'delete'])->whereNumber('id');
        Route::patch('/proveedores/{id}/toggle-estado', [ProveedorController::class, 'toggleEstado'])->whereNumber('id');
    });

    Route::get('productos', [ProductoController::class, 'index'])->name('api.productos.index');
    Route::get('productos/{producto}', [ProductoController::class, 'show']);
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('productos', [ProductoController::class, 'store']);
        Route::put('productos/{producto}', [ProductoController::class, 'update']);
        Route::patch('productos/{producto}', [ProductoController::class, 'update']);
        Route::delete('productos/{id}', [ProductoController::class, 'destroy']);
    });
    Route::get('/listaproductos', [ProductoController::class, 'listaProductos']);

    Route::get('unidadproductos', [UnidadProductoController::class, 'index']);
    Route::get('unidadproductos/{id}', [UnidadProductoController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('unidadproductos', [UnidadProductoController::class, 'store']);
        Route::put('unidadproductos/{unidadProducto}', [UnidadProductoController::class, 'update'])->whereNumber('unidadProducto');
        Route::delete('unidadproductos/{id}', [UnidadProductoController::class, 'destroy'])->whereNumber('id');
        Route::post('/unidadproductos/lote', [UnidadProductoController::class, 'storeLote']);
    });

    Route::get('tratamientos', [TratamientoController::class, 'index']);
    Route::get('tratamientos/form', [TratamientoController::class, 'tratamientosForm']);
    Route::get('tratamientos/{id}', [TratamientoController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('tratamientos', [TratamientoController::class, 'store']);
        Route::put('tratamientos/{tratamiento}', [TratamientoController::class, 'update'])->whereNumber('tratamiento');
        Route::delete('tratamientos/{id}', [TratamientoController::class, 'destroy'])->whereNumber('id');
        Route::post('/tratamientos/{id}/avanzar', [TratamientoController::class, 'avanzarEstado'])->whereNumber('id');
    });
    Route::get('tratamientos/tipo/{id}', [TratamientoController::class, 'tratamientosTipo'])->name('api.tratamientos.tipo');

    Route::post('aplicaciones', [AplicacionController::class, 'store']);
    Route::get('aplicaciones', [AplicacionController::class, 'index']);
    Route::get('aplicaciones/{id}', [AplicacionController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('aplicaciones/aprobar/{id}', [AplicacionController::class, 'aprobar'])->whereNumber('id');
        Route::post('aplicaciones/rechazar/{id}', [AplicacionController::class, 'rechazar'])->whereNumber('id');
        Route::delete('aplicaciones/{aplicacion}', [AplicacionController::class, 'destroy'])->whereNumber('aplicacion');
    });

    Route::get('/usuarios', [UsuarioController::class, 'index'])->name('api.usuarios.index');
    Route::get('usuarios/{id}', [UsuarioController::class, 'show'])->whereNumber('id');
    Route::middleware(RoleMiddleware::class)->group(function () {
        Route::post('/usuarios', [UsuarioController::class, 'store']);
        Route::delete('usuarios/{id}', [UsuarioController::class, 'destroy'])->whereNumber('id');
        Route::put('usuarios/{usuario}', [UsuarioController::class, 'update'])->whereNumber('usuario')
            ->missing(fn () => response()->json(['message' => 'Usuario no encontrado.'], 404));
    });
});
