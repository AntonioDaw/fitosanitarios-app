<?php

namespace Database\Seeders;

use App\Models\Producto;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class ProductoSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $nombresProductos = [
            'Fertilizante Orgánico BioGrow',
            'Insecticida Natural EcoKill',
            'Fungicida Cobre Verde',
            'Herbicida Selectivo AgroPlus',
            'Abono Líquido NutriFlor',
            'Enraizante RaízMax',
            'Corrector de pH TerraBalance',
            'Aminoácidos GreenForce',
            'Compost Granulado CampoFértil',
            'Estimulante Foliar VitaGrow',
            'Micorrizas RootSym',
            'Humus Líquido TierraViva',
            'Controlador de Plagas EcoShield',
            'Fertilizante NPK Ruramax',
            'Bioestimulante Foliar Campestre',
            'Regenerador de Suelo NutriSuelo',
            'Quelatos de Hierro FePlus',
            'Control Biológico TrichoBio',
            'Extracto de Algas Marinas AlgaGreen',
            'Mejorador de Sustrato Substratus',
        ];


        foreach ($nombresProductos as $nombre) {
            Producto::factory()->create([
                'nombre' => $nombre,
            ]);
        }
    }
}
