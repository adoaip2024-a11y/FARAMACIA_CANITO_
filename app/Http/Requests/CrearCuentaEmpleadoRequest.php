<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\ContrasenaSegura;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/** Cuenta de acceso para un empleado que todavía no tiene una. */
#[FailOnUnknownFields]
class CrearCuentaEmpleadoRequest extends FormRequest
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
            'login' => ['bail', 'required', 'string', 'regex:/\A[a-z0-9][a-z0-9._-]{2,49}\z/'],
            'id_rol' => ['bail', 'required', 'integer', 'min:1'],
        ] + ContrasenaSegura::reglas();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'login.required' => 'Escribe el nombre de usuario.',
            'login.string' => 'Escribe un nombre de usuario válido.',
            'login.regex' => 'El nombre de usuario debe tener entre 3 y 50 caracteres: letras sin tilde, números, punto, guion o guion bajo, y empezar con letra o número.',
            'id_rol.required' => 'Elige el rol de la cuenta.',
            'id_rol.integer' => 'Elige un rol activo de la lista.',
            'id_rol.min' => 'Elige un rol activo de la lista.',
        ] + ContrasenaSegura::mensajes();
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('login'))) {
            $this->merge(['login' => User::normalizeLogin($this->input('login'))]);
        }
    }
}
