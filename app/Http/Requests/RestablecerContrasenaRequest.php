<?php

namespace App\Http\Requests;

use App\Support\ContrasenaSegura;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/** Contraseña nueva que el administrador asigna a la cuenta de otro empleado. */
#[FailOnUnknownFields]
class RestablecerContrasenaRequest extends FormRequest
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
        return ContrasenaSegura::reglas();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ContrasenaSegura::mensajes();
    }
}
