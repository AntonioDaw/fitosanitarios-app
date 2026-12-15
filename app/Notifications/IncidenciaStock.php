<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class IncidenciaStock extends Notification
{
    public const TIPO = 'inventario.incidencia';

    public function __construct(private array $datos) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::TIPO;
    }

    public function toDatabase(object $notifiable): array
    {
        return $this->datos;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $nivel = $this->datos['severidad'];

        return (new MailMessage)
            ->subject($nivel === 'prioritaria' ? 'Incidencia prioritaria de inventario' : 'Aviso de inventario')
            ->line('Producto: '.$this->datos['producto'])
            ->line('Incidencia n.º '.$this->datos['incidencia_id'].'. Consulta el inventario para revisar las existencias.');
    }
}
