<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\ContrasenaSegura;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/** Cuenta de acceso para un empleado que todavía no tiene una. El usuario es un nombre simple o un correo, como la cuenta inicial. */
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
            'login' => ['bail', 'required', 'string', 'max:255', static function (string $attribute, mixed $value, Closure $fail): void {
                $nombre = preg_match('/\A[a-z0-9][a-z0-9._-]{2,49}\z/', (string) $value) === 1;
                if (! $nombre && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                    $fail('Escribe un nombre de usuario de 3 a 50 caracteres (letras sin tilde, números, punto, guion o guion bajo) o un correo electrónico válido, sin espacios.');
                }
            }],
            'id_rol' => ['bail', 'required', 'integer', 'min:1'],
        ] + ContrasenaSegura::reglas();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'login.required' => 'Escribe el nombre de usuario.',
            'login.string' => 'Escribe un nombre de usuario válido.',
            'login.max' => 'El nombre de usuario no debe superar los 255 caracteres.',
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
