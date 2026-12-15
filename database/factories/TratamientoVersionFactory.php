<?php

namespace Database\Factories;

use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TratamientoVersion> */
class TratamientoVersionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tratamiento_id' => fn () => Tratamiento::create([
                'tipo_id' => Tipo::factory()->create()->id, 'descripcion' => 'Tratamiento sintético', 'estado' => 1,
            ])->id,
            'actor_id' => User::factory()->state(['role' => 'admin']),
            'numero' => 1,
            'vigente_desde' => now()->utc()->subWeek(),
        ];
    }
}
