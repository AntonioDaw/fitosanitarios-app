<?php

namespace Tests\Feature;

use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use LogicException;
use Mockery\VerificationDirector;
use RuntimeException;
use Tests\TestCase;

class ApiErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_api_errors_use_json_without_an_accept_header(): void
    {
        $this->get('/api/me')->assertUnauthorized()->assertJsonStructure(['message']);
        $this->get('/api/ruta-inexistente')->assertNotFound()
            ->assertExactJson(['message' => 'Recurso no encontrado.']);
        $this->get('/api/login')->assertStatus(405)->assertHeader('Allow', 'POST')
            ->assertExactJson(['message' => 'Método no permitido.']);

        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->get('/api/tipos?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->post('/api/tipos')->assertForbidden()->assertExactJson(['error' => 'No autorizado']);
        $this->get('/api/tipos/999999')->assertNotFound()
            ->assertExactJson(['status' => 'error', 'message' => 'Tipo no encontrado']);
    }

    public function test_batch_exception_is_sanitized_in_body_and_logs_even_in_debug_mode(): void
    {
        config(['app.debug' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $product = Producto::factory()->create();
        $provider = $this->provider();
        DB::unprepared("CREATE TEMP TRIGGER fail_second_batch_unit BEFORE INSERT ON unidad_productos
            WHEN NEW.codigo_interno LIKE '%-002' BEGIN SELECT RAISE(ABORT, 'fixture-private-value'); END");
        $log = Log::spy();

        $response = $this->postJson('/api/unidadproductos/lote', [
            'producto_id' => $product->id, 'proveedor_id' => $provider->id, 'cantidad' => 2,
        ])->assertServerError()->assertExactJson([
            'message' => 'Error al registrar las unidades.',
            'error' => 'Error interno del servidor',
        ])->assertHeader('X-Error-Id');
        $id = $response->headers->get('X-Error-Id');
        // Mockery devuelve un verificador cuando el nombre del método ya se ha indicado.
        /** @var VerificationDirector $errores */
        $errores = $log->shouldHaveReceived('error');
        $errores->once()->withArgs(fn (string $message, array $context) => $message === 'Fallo de la API.'
            && $context === [
                'error_id' => $id,
                'method' => 'POST',
                'route' => 'api/unidadproductos/lote',
                'exception' => QueryException::class,
                'sqlstate' => '23000',
                'driver_code' => 19,
            ]
        );
        $this->assertDatabaseCount('unidad_productos', 0);
    }

    public function test_login_failure_preserves_its_error_key_without_exposing_exception_text(): void
    {
        config(['app.debug' => true]);
        $user = User::factory()->create();
        User::retrieved(fn () => throw new RuntimeException('fixture-private-value'));
        $response = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertServerError()->assertExactJson(['error' => 'Error interno del servidor']);
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
    }

    public function test_unavailable_response_preserves_status_and_retry_after(): void
    {
        Route::get('/api/test-unavailable', fn () => abort(503, 'fixture-private-value', ['Retry-After' => '60']));
        $this->get('/api/test-unavailable')->assertStatus(503)->assertHeader('Retry-After', '60')
            ->assertExactJson(['message' => 'Error interno del servidor']);
    }

    public function test_missing_treatment_product_keeps_the_message_without_echoing_the_application(): void
    {
        $worker = User::factory()->create(['role' => 'user']);
        $this->actingAs($worker, 'api');
        [$first, $second] = Producto::factory()->count(2)->create()->all();
        $treatment = Tratamiento::create([
            'tipo_id' => Tipo::factory()->create()->id, 'descripcion' => 'Prueba', 'estado' => 1,
        ]);
        $treatment->productos()->attach([$first->id, $second->id], ['cantidad_por_100_litros' => 1]);
        $sector = Parcela::factory()->create()->sectors()->create(['numero_sector' => 1]);
        $unit = UnidadProducto::create([
            'producto_id' => $first->id, 'proveedor_id' => $this->provider()->id, 'estado' => 0,
        ]);

        $this->postJson('/api/aplicaciones', [
            'user_id' => $worker->id, 'tratamiento_id' => $treatment->id, 'litros' => 500,
            'sectors' => [['id' => $sector->id, 'litros_aplicados' => 500]],
            'unidad_productos' => [['id' => $unit->id, 'estado' => 1]],
        ])->assertUnprocessable()
            ->assertExactJson(['message' => 'Debe incluir al menos una unidad de cada producto del tratamiento.']);
        $this->assertDatabaseCount('aplicacions', 0);
        $this->assertSame(0, $unit->refresh()->estado);
    }

    private function provider(): Proveedor
    {
        return Proveedor::create([
            'nombre' => 'Proveedor de pruebas', 'nif' => '00000000T', 'direccion' => 'Calle Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
    }
}
