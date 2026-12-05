<?php

namespace App\Http\Requests;

use App\Models\Categoria;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

#[FailOnUnknownFields]
class GuardarCategoriaRequest extends FormRequest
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
            'nombre' => ['bail', 'required', 'string', 'max:255', Rule::unique(Categoria::class, 'nombre')->ignore($this->route('categoria'), 'id_categoria')],
            'descripcion' => ['nullable', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 65535) {
                    $fail('La descripción no puede superar los 65535 bytes de su columna TEXT.');
                }
            }],
            'estado' => ['required', Rule::in([Categoria::ACTIVE_STATUS, Categoria::INACTIVE_STATUS])],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['nombre.required' => 'El nombre es obligatorio.', 'nombre.string' => 'El nombre debe ser texto.',
            'nombre.max' => 'El nombre no debe superar los 255 caracteres.', 'nombre.unique' => 'Ya existe una categoría con este nombre.',
            'descripcion.string' => 'La descripción debe ser texto.', 'estado.required' => 'Selecciona el estado de la categoría.',
            'estado.in' => 'El estado debe ser ACTIVO o INACTIVO.'];
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'descripcion'] as $campo) {
            if (is_string($this->input($campo))) {
                $valor = trim($this->input($campo));
                $this->merge([$campo => $valor === '' ? null : $valor]);
            }
        }
    }
}
