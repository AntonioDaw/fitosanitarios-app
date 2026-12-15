<?php

namespace App\Console\Commands;

use App\Enums\EstadoEntregaIncidencia as Estado;
use App\Models\EntregaIncidencia;
use App\Notifications\IncidenciaStock;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class EnviarAvisosInventario extends Command
{
    protected $signature = 'inventario:enviar-avisos';

    protected $description = 'Procesa las entregas de correo de incidencias ya confirmadas.';

    public function handle(): int
    {
        if (! config('inventory.mail_enabled')) {
            return self::SUCCESS;
        }

        EntregaIncidencia::where('canal', 'mail')->where('estado', Estado::Procesando)
            ->where('reclamada_en', '<=', now('UTC')->subMinutes(20))->update(['estado' => Estado::Incierta]);
        $entregas = $this->pendientes()->with(['incidencia.producto:id,nombre', 'destinatario:id,email,role,activo'])
            ->orderBy('id')->limit(100)->get();
        foreach ($entregas as $entrega) {
            $intento = $entrega->intentos + 1;
            $reclamada = $this->pendientes()->whereKey($entrega->id)->where('intentos', $entrega->intentos)
                ->update(['estado' => Estado::Procesando, 'reclamada_en' => now('UTC'), 'intentos' => $intento]);
            if ($reclamada === 1) {
                $entrega->intentos = $intento;
                $this->enviar($entrega);
            }
        }

        return self::SUCCESS;
    }

    /** @return Builder<EntregaIncidencia> */
    private function pendientes(): Builder
    {
        return EntregaIncidencia::where('canal', 'mail')->where('estado', Estado::Pendiente)
            ->where(fn ($query) => $query->whereNull('proximo_intento_en')->orWhere('proximo_intento_en', '<=', now('UTC')));
    }

    private function enviar(EntregaIncidencia $entrega): void
    {
        $destinatario = $entrega->destinatario;
        if (! $destinatario?->activo || $destinatario->role !== 'admin' || ! filter_var($destinatario->email, FILTER_VALIDATE_EMAIL)) {
            $this->finalizar($entrega, Estado::Fallida);

            return;
        }

        try {
            Mail::mailer();
        } catch (Throwable) {
            if ($entrega->intentos >= 3) {
                $this->finalizar($entrega, Estado::Fallida);
            } else {
                $this->finalizar($entrega, Estado::Pendiente, ['proximo_intento_en' => now('UTC')->addMinutes(5 * $entrega->intentos)]);
            }

            return;
        }

        try {
            $incidencia = $entrega->incidencia;
            $destinatario->notifyNow(new IncidenciaStock([
                'incidencia_id' => $incidencia->id, 'producto_id' => $incidencia->producto_id,
                'producto' => $incidencia->producto->nombre, 'evento' => $entrega->evento,
                'severidad' => $entrega->severidad ?? $incidencia->severidad->value,
            ]), ['mail']);
        } catch (Throwable) {
            // Una excepción del transporte no demuestra que el servidor rechazara el mensaje.
            $this->finalizar($entrega, Estado::Incierta);

            return;
        }
        $this->finalizar($entrega, Estado::Enviada, ['enviada_en' => now('UTC')]);
    }

    private function finalizar(EntregaIncidencia $entrega, Estado $estado, array $datos = []): void
    {
        EntregaIncidencia::whereKey($entrega->id)->where('estado', Estado::Procesando)
            ->update($datos + ['estado' => $estado, 'proximo_intento_en' => null]);
        if (in_array($estado, [Estado::Incierta, Estado::Fallida], true)) {
            Log::warning('Entrega de inventario sin confirmar.', ['entrega_id' => $entrega->id, 'estado' => $estado->value]);
        }
    }
}
