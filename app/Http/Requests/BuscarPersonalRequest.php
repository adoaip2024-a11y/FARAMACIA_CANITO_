<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BuscarPersonalRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isActive() === true && $this->user()->isAdministrator();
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
            'estado' => ['nullable', Rule::in(['ACTIVO', 'INACTIVO'])],
            'por_pagina' => ['sometimes', 'integer', 'between:1,100'],
            'pagina' => ['sometimes', 'integer', 'between:1,100000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['buscar.string' => 'La búsqueda debe ser texto.', 'buscar.max' => 'La búsqueda no debe superar los 255 caracteres.',
            'estado.in' => 'Elige un estado de la lista.', 'por_pagina.between' => 'Selecciona entre 1 y 100 resultados por página.',
            'pagina.between' => 'La página debe estar entre 1 y 100000.'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('buscar'))) {
            $this->merge(['buscar' => trim($this->input('buscar'))]);
        }
    }
}
