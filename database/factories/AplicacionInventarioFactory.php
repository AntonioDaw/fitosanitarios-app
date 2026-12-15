<?php

namespace Database\Factories;

use App\Enums\EstadoAplicacionInventario;
use App\Models\AplicacionInventario;
use App\Models\TratamientoVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AplicacionInventario> */
class AplicacionInventarioFactory extends Factory
{
    public function definition(): array
    {
        return [
            'version_id' => TratamientoVersion::factory(),
            'tratamiento_id' => fn (array $atributos) => TratamientoVersion::findOrFail($atributos['version_id'])->tratamiento_id,
            'autor_id' => User::factory()->state(['role' => 'user']),
            'fecha_realizacion' => now('Europe/Madrid')->subDay()->toDateString(),
            'estado_flujo' => EstadoAplicacionInventario::Pendiente,
        ];
    }
}
