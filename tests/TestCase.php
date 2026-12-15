<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function recibirInventario(array $datos, ?string $clave = null): TestResponse
    {
        return $this->postJson('/api/v2/inventario/adquisiciones', $datos, ['Idempotency-Key' => $clave ?? (string) Str::uuid()]);
    }
}
