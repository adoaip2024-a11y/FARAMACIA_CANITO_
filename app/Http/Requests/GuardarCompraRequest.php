<?php

namespace App\Http\Requests;

use App\Models\Proveedor;
use App\Services\ConversionPresentacionService;
use App\Services\ImporteCompraService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[FailOnUnknownFields]
class GuardarCompraRequest extends FormRequest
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
    public function rules(ConversionPresentacionService $conversiones, ImporteCompraService $importes): array
    {
        return [
            'fecha' => ['required', 'date_format:Y-m-d'],
            'id_proveedor' => ['required', 'integer', 'min:1', Rule::exists(Proveedor::class, 'id_proveedor')],
            'nro_documento' => ['required', 'string', 'max:255'],
            'detalles' => ['required', 'array', 'min:1', 'max:50'],
            'detalles.*' => ['required', 'array:id_unidad_comercial,cantidad,costo_unitario'],
            'detalles.*.id_unidad_comercial' => ['bail', 'required', function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
                try {
                    $conversiones->entero($value, $attribute);
                } catch (ValidationException) {
                    $fail('Selecciona una presentación válida.');
                }
            }],
            'detalles.*.cantidad' => ['bail', 'required', function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
                try {
                    $conversiones->entero($value, $attribute);
                } catch (ValidationException) {
                    $fail('Introduce una cantidad comercial entera positiva.');
                }
            }],
            'detalles.*.costo_unitario' => ['bail', 'required', function (string $attribute, mixed $value, Closure $fail) use ($importes): void {
                try {
                    $importes->importe($value, $attribute);
                } catch (ValidationException) {
                    $fail('Introduce un costo no negativo con hasta cuatro decimales.');
                }
            }],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nro_documento'))) {
            $valor = trim($this->input('nro_documento'));
            $this->merge(['nro_documento' => $valor === '' ? null : $valor]);
        }
    }
}
