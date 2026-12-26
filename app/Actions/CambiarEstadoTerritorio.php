<?php

namespace App\Actions;

use App\Models\CambioEstadoTerritorio;
use App\Models\Parcela;
use App\Models\Sector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CambiarEstadoTerritorio
{
    /**
     * Bloquea primero la parcela y después el sector. El evento y el flag se confirman juntos.
     *
     * @return array{entidad: Model, cambio: CambioEstadoTerritorio}
     */
    public function ejecutar(string $tipo, int $id, bool $activo, int $actorId, ?string $motivo): array
    {
        return DB::transaction(function () use ($tipo, $id, $activo, $actorId, $motivo): array {
            if ($tipo === 'parcela') {
                $parcela = Parcela::whereKey($id)->lockForUpdate()->firstOrFail();
                $entidad = $parcela;
            } else {
                $parcelaId = Sector::whereKey($id)->value('parcela_id');
                abort_if($parcelaId === null, 404);
                $parcela = Parcela::whereKey($parcelaId)->lockForUpdate()->firstOrFail();
                $entidad = Sector::whereKey($id)->lockForUpdate()->firstOrFail();
                abort_if($entidad->parcela_id !== $parcela->id, 409, 'La parcela del sector ha cambiado.');
                abort_if(! $parcela->activo, 409, 'La parcela está inactiva.');
            }

            abort_if((bool) $entidad->activo === $activo, 409, 'La entidad ya está en el estado solicitado.');
            $entidad->activo = $activo;
            $entidad->save();
            $cambio = CambioEstadoTerritorio::create([
                'parcela_id' => $tipo === 'parcela' ? $id : null,
                'sector_id' => $tipo === 'sector' ? $id : null,
                'accion' => $activo ? 'reactivacion' : 'desactivacion',
                'motivo' => $motivo,
                'actor_id' => $actorId,
                'ocurrido_en' => now('UTC'),
            ]);

            return ['entidad' => $entidad, 'cambio' => $cambio->load('actor:id,name')];
        }, 3);
    }
}
