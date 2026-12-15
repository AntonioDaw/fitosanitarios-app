<?php

namespace Database\Factories;

use App\Enums\UnidadBaseInventario;
use App\Models\LoteInventario;
use App\Models\Producto;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LoteInventario> */
class LoteInventarioFactory extends Factory
{
    public function definition(): array
    {
        return [
            'producto_id' => Producto::factory()->state(['unidad_base' => UnidadBaseInventario::Litros]),
            'numero_fabricacion' => fake()->unique()->bothify('LOTE-####-??'),
            'caduca_el' => null,
        ];
    }
}
