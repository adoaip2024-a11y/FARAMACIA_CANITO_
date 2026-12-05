<?php

namespace App\Http\Requests;

use App\Models\Producto;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BuscarProductosRequest extends FormRequest
{
    protected $redirectRoute = 'catalogo.productos.index';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'buscar' => ['nullable', 'string', 'max:255'],
            'cod_barra' => ['nullable', 'string', 'max:255'],
            'id_categoria' => ['nullable', 'integer', 'min:1'],
            'id_forma_farmaceutica' => ['nullable', 'integer', 'min:1'],
            'estado' => ['nullable', Rule::in([Producto::ACTIVE_STATUS, Producto::INACTIVE_STATUS])],
            'por_pagina' => ['sometimes', 'integer', 'between:1,100'],
            'pagina' => ['sometimes', 'integer', 'between:1,100000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'buscar.string' => 'La búsqueda debe ser texto.',
            'buscar.max' => 'La búsqueda no debe superar los 255 caracteres.',
            'cod_barra.string' => 'El código de barras debe ser texto.',
            'cod_barra.max' => 'El código de barras no debe superar los 255 caracteres.',
            'id_categoria.integer' => 'Selecciona una categoría válida.',
            'id_categoria.min' => 'Selecciona una categoría válida.',
            'id_forma_farmaceutica.integer' => 'Selecciona una forma farmacéutica válida.',
            'id_forma_farmaceutica.min' => 'Selecciona una forma farmacéutica válida.',
            'estado.in' => 'El estado debe ser ACTIVO o INACTIVO.',
            'por_pagina.integer' => 'La cantidad por página debe ser un entero.',
            'por_pagina.between' => 'La cantidad por página debe estar entre 1 y 100.',
            'pagina.integer' => 'La página debe ser un entero.',
            'pagina.between' => 'La página debe estar entre 1 y 100000.',
        ];
    }

    /** @return array{buscar?: ?string, cod_barra?: ?string, id_categoria?: int|string|null, id_forma_farmaceutica?: int|string|null, estado?: ?string} */
    public function filtros(): array
    {
        return $this->safe()->only(['buscar', 'cod_barra', 'id_categoria', 'id_forma_farmaceutica', 'estado']);
    }

    protected function prepareForValidation(): void
    {
        foreach (['buscar', 'cod_barra'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
    }
}
