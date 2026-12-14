<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PaginationRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'between:1,2147483647'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    /** Conserva el tamaño de página del contrato HTTP cuando el cliente lo omite. */
    public function perPage(): int
    {
        return (int) $this->validated('per_page', 10);
    }

    public function pageNumber(): int
    {
        return (int) $this->validated('page', 1);
    }
}
