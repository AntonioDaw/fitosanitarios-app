<?php

namespace App\Enums;

enum ModalidadAnulacion: string
{
    case ConReintegro = 'con_reintegro';
    case SinReintegro = 'sin_reintegro';
}
