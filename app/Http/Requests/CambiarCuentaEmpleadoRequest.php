<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Cambio del rol o del estado de la cuenta de otro empleado: llega uno de los dos campos. */
#[FailOnUnknownFields]
class CambiarCuentaEmpleadoRequest extends FormRequest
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
            'id_rol' => ['bail', 'required_without:estado', 'prohibits:estado', 'integer', 'min:1'],
            'estado' => ['bail', 'required_without:id_rol', Rule::in(['ACTIVO', 'INACTIVO'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'id_rol.required_without' => 'Elige el nuevo rol o el nuevo estado de la cuenta.',
            'estado.required_without' => 'Elige el nuevo rol o el nuevo estado de la cuenta.',
            'id_rol.prohibits' => 'Cambia el rol o el estado, uno a la vez.',
            'id_rol.integer' => 'Elige un rol activo de la lista.',
            'id_rol.min' => 'Elige un rol activo de la lista.',
            'estado.in' => 'Elige un estado válido para la cuenta.',
        ];
    }
}
