<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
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
}
