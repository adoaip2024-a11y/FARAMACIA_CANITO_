<?php

namespace App\Http\Requests;

use App\Models\Categoria;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ConsultarCatalogosRequest extends FormRequest
{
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
            'estado' => $this->routeIs('catalogo.categorias.index')
                ? ['sometimes', 'required', Rule::in([Categoria::ACTIVE_STATUS, Categoria::INACTIVE_STATUS])]
                : ['prohibited'],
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
            'estado.required' => 'Indica el estado de las categorías.',
            'estado.in' => 'El estado debe ser ACTIVO o INACTIVO.',
            'estado.prohibited' => 'Este catálogo no tiene un campo estado.',
            'por_pagina.integer' => 'La cantidad por página debe ser un entero.',
            'por_pagina.between' => 'La cantidad por página debe estar entre 1 y 100.',
            'pagina.integer' => 'La página debe ser un entero.',
            'pagina.between' => 'La página debe estar entre 1 y 100000.',
        ];
    }

    public function busqueda(): ?string
    {
        return $this->validated('buscar');
    }

    protected function prepareForValidation(): void
    {
        $buscar = $this->input('buscar');
        if (is_string($buscar)) {
            $this->merge(['buscar' => trim($buscar)]);
        }
    }
}
