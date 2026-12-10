<?php

namespace Database\Seeders;

use App\Models\Parcela;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ParcelaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $nombresParcelas = [
            'El Olivar',
            'La Viña Vieja',
            'Los Almendros',
            'La Cañada',
            'El Prado Alto',
            'Las Encinas',
            'El Campillo',
            'La Vega Baja',
            'El Robledal',
            'La Dehesa',
            'Los Pinares',
            'El Nogal',
            'La Higuera',
            'Los Jarales',
            'El Valle Seco',
        ];

        foreach ($nombresParcelas as $nombre) {
            Parcela::factory()->create([
                'nombre' => $nombre,
            ]);
        }
    }
}
