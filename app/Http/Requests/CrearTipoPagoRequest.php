<?php

namespace App\Http\Requests;

use App\Services\VentaPagoService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
        return ['medio' => ['required', 'string', Rule::in(VentaPagoService::MEDIOS)]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['medio.required' => 'Elige el método de pago que quieres crear.', 'medio.string' => 'Elige Efectivo o QR.',
            'medio.in' => 'Solo se pueden crear Efectivo y QR, los medios que acepta la venta.'];
    }
}
