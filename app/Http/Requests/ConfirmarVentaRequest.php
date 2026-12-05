<?php

namespace App\Http\Requests;

use App\Services\ConversionPresentacionService;
use App\Services\ImporteCompraService;
use App\Services\VentaPagoService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[FailOnUnknownFields]
class ConfirmarVentaRequest extends FormRequest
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
        $id = static function (string $campo, mixed $valor, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->entero($valor, $campo);
            } catch (ValidationException) {
                $fail('Selecciona un identificador válido.');
            }
        };
        $cantidad = static function (string $campo, mixed $valor, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->cantidadMovimiento($valor);
            } catch (ValidationException) {
                $fail('Introduce una cantidad entera positiva. No se admiten fracciones de presentaciones.');
            }
        };
        $importe = static function (string $campo, mixed $valor, Closure $fail) use ($importes): void {
            try {
                if ($importes->importe($valor, $campo) === '0.0000') {
                    $fail('El importe debe ser positivo.');
                }
            } catch (ValidationException) {
                $fail('Introduce un importe positivo con punto decimal y hasta cuatro decimales.');
            }
        };

        return [
            'nro_comprobante' => ['required', 'string', 'max:255'],
            'id_cliente' => ['nullable', $id],
            'detalles' => ['required', 'array', 'min:1', 'max:50'],
            'detalles.*' => ['required', 'array:id_unidad_comercial,cantidad,precio_esperado'],
            'detalles.*.id_unidad_comercial' => ['required', $id],
            'detalles.*.cantidad' => ['required', $cantidad],
            'detalles.*.precio_esperado' => ['required', $importe],
            'pagos' => ['required', 'array', 'min:1', 'max:2'],
            'pagos.*' => ['required', 'array:medio,monto,referencia_pago'],
            'pagos.*.medio' => ['required', Rule::in(VentaPagoService::MEDIOS)],
            'pagos.*.monto' => ['required', $importe],
            'pagos.*.referencia_pago' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('nro_comprobante'))) {
            $valor = trim($this->input('nro_comprobante'));
            $this->merge(['nro_comprobante' => $valor === '' ? null : $valor]);
        }
    }
}
