<?php

namespace App\Http\Requests;

use App\Models\Empleado;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[FailOnUnknownFields]
class CrearCargoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isActive() === true && $this->user()->isAdministrator();
    }

    public function rules(): array
    {
        return [
            'nombre_cargo' => ['bail', 'required', 'string', 'max:255'],
            'empleado' => ['bail', 'nullable', 'integer', 'min:1', Rule::exists(Empleado::class, 'id_empleado')],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre_cargo.required' => 'Escribe el nombre del cargo.',
            'nombre_cargo.string' => 'El nombre del cargo debe ser texto.',
            'nombre_cargo.max' => 'El cargo admite hasta 255 caracteres.',
            'empleado.exists' => 'El empleado seleccionado ya no existe.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nombre_cargo'))) {
            $this->merge(['nombre_cargo' => Str::squish($this->input('nombre_cargo'))]);
        }
    }
}
