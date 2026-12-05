<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BuscarInventarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isActive() === true && $this->user()->isAdministrator();
    }

    public function rules(): array
    {
        $rules = [
            'buscar' => ['nullable', 'string', 'max:255'], 'cod_barra' => ['nullable', 'string', 'max:255'],
            'buscar_lote' => ['nullable', 'string', 'max:255'],
            'id_categoria' => ['nullable', 'integer', 'min:1'], 'id_forma_farmaceutica' => ['nullable', 'integer', 'min:1'],
            'id_producto' => ['nullable', 'integer', 'min:1'], 'id_lote' => ['nullable', 'integer', 'min:1'], 'solo_con_stock' => ['sometimes', 'boolean'],
            'estado' => ['nullable', Rule::in(['ACTIVO', 'INACTIVO'])],
            'estado_lote' => ['nullable', Rule::in(['PENDIENTE', 'ACTIVO', 'BLOQUEADO', 'CANCELADO'])],
            'vencimiento' => ['nullable', Rule::in(['vencidos', 'proximos', 'vigentes', 'sin_fecha'])],
            'tipo' => ['nullable', Rule::in(['COMPRA', 'VENTA', 'INGRESO', 'EGRESO', 'APERTURA'])],
            'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d'],
            'pagina' => ['sometimes', 'integer', 'between:1,100000'], 'por_pagina' => ['sometimes', 'integer', 'between:1,100'],
        ];
        if ($this->filled('desde')) {
            $rules['hasta'][] = 'after_or_equal:desde';
        }

        return $rules;
    }

    public function filtros(): array
    {
        $filtros = $this->safe()->except(['pagina', 'por_pagina']);
        $filtros['solo_con_stock'] = $this->boolean('solo_con_stock', true) ? '1' : '0';

        return $filtros;
    }

    protected function prepareForValidation(): void
    {
        foreach (['buscar', 'cod_barra', 'buscar_lote'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }
}
