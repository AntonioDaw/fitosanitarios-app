<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class CatalogListRequest extends PaginationRequest
{
    public function validationData(): array
    {
        $data = parent::validationData();
        if (is_string($data['sort_dir'] ?? null)) {
            $data['sort_dir'] = strtolower($data['sort_dir']);
        }

        if ($this->routeIs('api.tratamientos.tipo')) {
            $data['tipo_id'] = $this->route('id');
        }

        return $data;
    }

    /** Cada catálogo limita la ordenación a columnas de su propio modelo. */
    public function rules(): array
    {
        $columns = match ($this->route()->getName()) {
            'api.cultivos.index' => ['id', 'nombre', 'tipo_id', 'created_at', 'updated_at'],
            'api.parcelas.index' => ['id', 'nombre', 'numero_parcela', 'area', 'created_at', 'updated_at'],
            'api.productos.index' => $this->columnasProductos(),
            'api.usuarios.index' => ['id', 'name', 'email', 'role', 'created_at', 'updated_at'],
            'api.tratamientos.tipo' => ['id', 'tipo_id', 'descripcion', 'estado', 'created_at', 'updated_at'],
            default => throw new \LogicException('Falta configurar la ordenación del catálogo.'),
        };

        $rules = $this->routeIs('api.tratamientos.tipo')
            ? ['tipo_id' => ['required', 'integer', 'min:1']]
            : parent::rules();

        return $rules + [
            ...($this->routeIs('api.parcelas.index') ? ['estado' => ['sometimes', Rule::in(['activos', 'inactivos', 'todos'])]] : []),
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_by' => ['sometimes', 'string', Rule::in($columns)],
            'sort_dir' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
        ];
    }

    private function columnasProductos(): array
    {
        $columnas = ['id', 'nombre', 'sustancia_activa', 'presentacion', 'uso', 'estado', 'created_at', 'updated_at'];
        if ($this->user('api')?->role === 'admin') {
            $columnas[] = 'precio';
        }

        return $columnas;
    }
}
