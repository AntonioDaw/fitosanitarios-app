<?php

namespace App\Actions;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Sector;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GestionarPlantacion
{
    /**
     * La lectura previa solo identifica la parcela a bloquear; su vínculo se comprueba de nuevo bajo bloqueo.
     *
     * @return array{parcela_id: int, cultivo_id: int, sector_ids: array<int, int>}
     */
    public function plantarIndividual(int $cultivoId, int $sectorId): array
    {
        $parcelaId = Sector::whereKey($sectorId)->value('parcela_id');
        abort_if($parcelaId === null, 404);

        return $this->plantar((int) $parcelaId, $cultivoId, [$sectorId], occupiedStatus: 400);
    }

    /**
     * Confirma todos los vínculos en una transacción, bloqueando parcela, sectores por ID y variedad en ese orden.
     *
     * @param  array<int, int|string>  $sectorIds
     * @return array{parcela_id: int, cultivo_id: int, sector_ids: array<int, int>}
     */
    public function plantar(int $parcelaId, int $cultivoId, array $sectorIds, int $occupiedStatus = 409): array
    {
        $ids = array_map('intval', $sectorIds);
        if ($ids === [] || count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['sector_ids' => 'Selecciona sectores distintos.']);
        }
        sort($ids, SORT_NUMERIC);

        return DB::transaction(function () use ($parcelaId, $cultivoId, $ids, $occupiedStatus): array {
            $parcela = Parcela::whereKey($parcelaId)->lockForUpdate()->firstOrFail();
            $this->conflictoUnless($parcela->activo, 'PARCELA_INACTIVA', 'La parcela está inactiva.');

            $sectores = Sector::whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id', 'parcela_id', 'activo']);
            if ($sectores->count() !== count($ids) || $sectores->contains(fn (Sector $sector) => $sector->parcela_id !== $parcelaId)) {
                throw ValidationException::withMessages(['sector_ids' => 'Todos los sectores deben existir y pertenecer a la parcela.']);
            }
            $this->conflictoUnless($sectores->every(fn (Sector $sector) => $sector->activo),
                'SECTOR_INACTIVO', 'Hay sectores inactivos.');

            $cultivo = Cultivo::whereKey($cultivoId)->lockForUpdate()->firstOrFail();
            $ocupados = DB::table('cultivo_sector')->whereIn('sector_id', $ids)->exists();
            $this->conflictoUnless(! $ocupados, 'SECTOR_OCUPADO', 'Hay sectores ya plantados.', $occupiedStatus);

            $cultivo->sectores()->attach($ids);

            return ['parcela_id' => $parcelaId, 'cultivo_id' => $cultivoId, 'sector_ids' => $ids];
        }, 3);
    }

    /** @return array{sector_id: int, parcela_id: int, cultivo_id: int} */
    public function desplantar(int $sectorId): array
    {
        $parcelaId = Sector::whereKey($sectorId)->value('parcela_id');
        abort_if($parcelaId === null, 404);

        return DB::transaction(function () use ($sectorId, $parcelaId): array {
            $parcela = Parcela::whereKey($parcelaId)->lockForUpdate()->firstOrFail();
            $sector = Sector::whereKey($sectorId)->lockForUpdate()->firstOrFail();
            $this->conflictoUnless($sector->parcela_id === $parcela->id && $parcela->activo && $sector->activo,
                'SECTOR_NO_DISPONIBLE', 'El sector no está disponible.');

            $cultivos = DB::table('cultivo_sector')->where('sector_id', $sectorId)->orderBy('cultivo_id')
                ->lockForUpdate()->pluck('cultivo_id');
            $this->conflictoUnless($cultivos->count() === 1, $cultivos->isEmpty() ? 'SECTOR_VACIO' : 'SECTOR_AMBIGUO',
                $cultivos->isEmpty() ? 'El sector está vacío.' : 'El sector tiene varias variedades.');

            $cultivoId = (int) $cultivos->sole();
            $sector->cultivos()->detach($cultivoId);

            return ['sector_id' => $sectorId, 'parcela_id' => $parcela->id, 'cultivo_id' => $cultivoId];
        }, 3);
    }

    private function conflictoUnless(bool $condicion, string $codigo, string $mensaje, int $status = 409): void
    {
        if (! $condicion) {
            throw new HttpResponseException(response()->json(['code' => $codigo, 'message' => $mensaje], $status));
        }
    }
}
