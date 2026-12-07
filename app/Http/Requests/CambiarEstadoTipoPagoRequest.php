<?php

namespace App\Http\Requests;

use App\Models\TipoPago;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

#[FailOnUnknownFields]
class CambiarEstadoTipoPagoRequest extends FormRequest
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
        return ['estado' => ['required', 'string', Rule::in([TipoPago::ACTIVE_STATUS, TipoPago::INACTIVE_STATUS])]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['estado.required' => 'Elige Activo o Inactivo.', 'estado.string' => 'Elige Activo o Inactivo.', 'estado.in' => 'Elige Activo o Inactivo.'];
    }
}
