<?php

namespace App\Policies;

use App\Models\AplicacionInventario;
use App\Models\User;

class AplicacionInventarioPolicy
{
    public function view(User $actor, AplicacionInventario $aplicacion): bool
    {
        return $actor->role === 'admin' || (int) $aplicacion->autor_id === (int) $actor->id;
    }

    public function resolve(User $actor, AplicacionInventario $aplicacion): bool
    {
        return $actor->role === 'admin';
    }
}
