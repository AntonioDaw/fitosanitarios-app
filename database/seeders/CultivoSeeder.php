<?php

namespace Database\Seeders;

use App\Models\Cultivo;
use App\Models\Tipo;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class CultivoSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $variedadesPorTipo = [
            '1' => ['Camarosa', 'Albion', 'San Andreas', 'Monterey'],
            '2' => ['Biloxi', 'Misty', 'Legacy', 'Star'],
            '3' => ['Heritage', 'Autumn Bliss', 'Tulameen', 'Caroline'],
            '4' => ['Chester', 'Triple Crown', 'Navaho', 'Ouachita'],
        ];

        $tipos = Tipo::all();

        if ($tipos->isEmpty()) {
            $this->command->info('No hay tipos disponibles en la base de datos.');
            return;
        }

        foreach ($tipos as $tipo) {
            $variedades = $variedadesPorTipo[$tipo->id] ?? [];

            foreach ($variedades as $nombre) {
                Cultivo::create([
                    'nombre' => $nombre,
                    'tipo_id' => $tipo->id,
                ]);
            }
        }

        $this->command->info('Cultivos creados con nombres personalizados y asociados a los tipos.');
    }
}
