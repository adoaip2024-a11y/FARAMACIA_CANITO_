<?php

namespace App\Http\Requests;

use App\Support\CatalogoFarmaceutico;
use Closure;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

#[FailOnUnknownFields]
class GuardarCatalogoFarmaceuticoRequest extends FormRequest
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
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        $rules = [
            'nombre' => ['bail', 'required', 'string', 'max:255'],
        ];

        if ($this->route('catalogo') === CatalogoFarmaceutico::Medida) {
            $rules['sigla'] = ['bail', 'required', 'string', 'max:255'];
        } else {
            $rules['descripcion'] = ['bail', 'nullable', 'string', static function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 65535) {
                    $fail('La descripción no puede superar los 65.535 bytes.');
                }
            }];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.string' => 'El nombre debe ser texto.',
            'nombre.max' => 'El nombre no debe superar los 255 caracteres.',
            'sigla.required' => 'La sigla es obligatoria.',
            'sigla.string' => 'La sigla debe ser texto.',
            'sigla.max' => 'La sigla no debe superar los 255 caracteres.',
            'descripcion.string' => 'La descripción debe ser texto.',
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'sigla', 'descripcion'] as $campo) {
            $valor = $this->input($campo);
            if (is_string($valor)) {
                $valor = Str::trim($valor);
                $this->merge([$campo => $valor === '' ? null : $valor]);
            }
        }
    }
}
