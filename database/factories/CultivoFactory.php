<?php

namespace Database\Factories;

use App\Models\Cultivo;
use App\Models\Tipo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Cultivo>
 */
class CultivoFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre' => $this->faker->word(),
            'tipo_id' => Tipo::factory(), // Crear un tipo asociado al cultivo
        ];
    }
}
