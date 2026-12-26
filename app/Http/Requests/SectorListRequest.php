<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class SectorListRequest extends PaginationRequest
{
    public function rules(): array
    {
        return parent::rules() + ['estado' => ['sometimes', Rule::in(['activos', 'inactivos', 'todos'])]];
    }
}
