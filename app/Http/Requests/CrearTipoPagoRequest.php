<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

#[FailOnUnknownFields]
class CrearTipoPagoRequest extends FormRequest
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
        return ['nombre' => ['required', 'string', 'max:255']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['nombre.required' => 'Escribe el nombre del método de pago, por ejemplo Tarjeta.', 'nombre.string' => 'El nombre debe ser texto.',
            'nombre.max' => 'El nombre no debe superar los 255 caracteres.'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nombre'))) {
            $nombre = Str::squish($this->input('nombre'));
            $this->merge(['nombre' => $nombre === '' ? null : $nombre]);
        }
    }
}
