<?php

namespace App\Http\Requests;

use App\Support\ContrasenaSegura;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/** Cambio de la contraseña propia: cualquier cuenta activa, con su contraseña actual. */
#[FailOnUnknownFields]
class CambiarContrasenaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->isActive() === true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['password_actual' => ['required', 'string', 'max:4096']] + ContrasenaSegura::reglas();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['password_actual.required' => 'Escribe tu contraseña actual.', 'password_actual.string' => 'Escribe tu contraseña actual.',
            'password_actual.max' => 'La contraseña actual es demasiado larga.'] + ContrasenaSegura::mensajes();
    }
}
