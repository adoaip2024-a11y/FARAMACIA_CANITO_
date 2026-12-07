<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Datos de un empleado. Al registrarlo queda ACTIVO; el estado solo se cambia al editarlo. */
#[FailOnUnknownFields]
class GuardarEmpleadoRequest extends FormRequest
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
        $hoy = CarbonImmutable::now('America/La_Paz')->toDateString();

        return [
            'nombre' => ['required', 'string', 'max:255'],
            'paterno' => ['nullable', 'required_without:materno', 'string', 'max:255'],
            'materno' => ['nullable', 'string', 'max:255'],
            'ci' => ['required', 'string', 'max:255'],
            'telefono' => ['nullable', 'string', 'max:255'],
            'direccion' => ['nullable', 'string', 'max:255'],
            'sueldo' => ['bail', 'required', static function (string $attribute, mixed $value, Closure $fail): void {
                if ((! is_int($value) && ! is_string($value))
                    || preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?\z/', (string) $value) !== 1) {
                    $fail('El sueldo admite hasta catorce dígitos enteros y cuatro decimales, con punto decimal y sin valores negativos.');
                }
            }],
            'fecha_contratacion' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.$hoy],
            'estado' => $this->isMethod('POST') ? ['prohibited'] : ['required', Rule::in(['ACTIVO', 'INACTIVO'])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'max' => 'El campo :attribute no debe superar los 255 caracteres.',
            'paterno.required_without' => 'Registra al menos un apellido: paterno o materno.',
            'fecha_contratacion.date_format' => 'Elige una fecha de contratación válida.',
            'fecha_contratacion.after_or_equal' => 'Elige una fecha de contratación válida.',
            'fecha_contratacion.before_or_equal' => 'La fecha de contratación no puede ser posterior a hoy.',
            'estado.in' => 'Elige un estado de la lista.',
            'estado.prohibited' => 'El empleado nuevo se registra activo.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['nombre' => 'nombre', 'paterno' => 'apellido paterno', 'materno' => 'apellido materno', 'ci' => 'CI', 'telefono' => 'teléfono',
            'direccion' => 'dirección', 'sueldo' => 'sueldo', 'fecha_contratacion' => 'fecha de contratación', 'estado' => 'estado'];
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'paterno', 'materno', 'ci', 'telefono', 'direccion', 'sueldo', 'fecha_contratacion'] as $campo) {
            if (is_string($this->input($campo))) {
                $valor = trim($this->input($campo));
                $this->merge([$campo => $valor === '' ? null : $valor]);
            }
        }
    }
}
