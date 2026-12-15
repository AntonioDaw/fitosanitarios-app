<?php

namespace App\Console\Commands;

use App\Actions\ActualizarIncidenciasInventario;
use App\Models\Producto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RevisarInventario extends Command
{
    protected $signature = 'inventario:revisar-incidencias';

    protected $description = 'Reevalúa el stock utilizable con la fecha operativa de Madrid.';

    public function handle(ActualizarIncidenciasInventario $actualizar): int
    {
        Producto::whereNotNull('unidad_base')->select('id')->chunkById(100,
            fn ($productos) => DB::transaction(fn () => $actualizar($productos->modelKeys()), attempts: 3));

        return self::SUCCESS;
    }
}
