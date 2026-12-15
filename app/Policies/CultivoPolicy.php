<?php

namespace App\Policies;

use App\Models\Cultivo;
use App\Models\User;

class CultivoPolicy
{
    public function update(User $actor, Cultivo $cultivo): bool
    {
        return ! $cultivo->sectores()->exists();
    }
}
