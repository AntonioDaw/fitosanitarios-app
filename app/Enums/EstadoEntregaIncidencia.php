<?php

namespace App\Enums;

enum EstadoEntregaIncidencia: string
{
    case Pendiente = 'pendiente';
    case Procesando = 'procesando';
    case Enviada = 'enviada';
    case Fallida = 'fallida';
    case Incierta = 'incierta';
}
