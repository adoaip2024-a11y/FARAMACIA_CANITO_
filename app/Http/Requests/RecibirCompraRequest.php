<?php

namespace App\Http\Requests;

use App\Services\ConversionPresentacionService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

#[FailOnUnknownFields]
class RecibirCompraRequest extends FormRequest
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
    public function rules(ConversionPresentacionService $conversiones): array
    {
        $id = static function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->entero($value, $attribute);
            } catch (ValidationException) {
                $fail('Selecciona un identificador válido.');
            }
        };
        $cantidad = static function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->cantidadMovimiento($value);
            } catch (ValidationException) {
                $fail('Introduce una cantidad física entera positiva dentro del rango admitido.');
            }
        };

        return [
            'detalles' => ['required', 'array', 'min:1', 'max:50'],
            'detalles.*' => ['required', 'array:id_detalle_compra,lotes'],
            'detalles.*.id_detalle_compra' => ['required', $id],
            'detalles.*.lotes' => ['required', 'array', 'min:1', 'max:100'],
            'detalles.*.lotes.*' => ['required', 'array:codigo_lote,fecha_fabricacion,fecha_vencimiento,id_posicion,cantidad'],
            'detalles.*.lotes.*.codigo_lote' => ['required', 'string', 'max:255'],
            'detalles.*.lotes.*.fecha_fabricacion' => ['nullable', 'date_format:Y-m-d'],
            'detalles.*.lotes.*.fecha_vencimiento' => ['nullable', 'date_format:Y-m-d'],
            'detalles.*.lotes.*.id_posicion' => ['required', $id],
            'detalles.*.lotes.*.cantidad' => ['required', $cantidad],
        ];
    }

    protected function prepareForValidation(): void
    {
        $detalles = $this->input('detalles');
        if (! is_array($detalles)) {
            return;
        }
        foreach ($detalles as &$detalle) {
            if (! is_array($detalle) || ! is_array($detalle['lotes'] ?? null)) {
                continue;
            }
            foreach ($detalle['lotes'] as &$lote) {
                if (is_array($lote) && is_string($lote['codigo_lote'] ?? null)) {
                    $codigo = trim($lote['codigo_lote']);
                    $lote['codigo_lote'] = $codigo === '' ? null : $codigo;
                }
            }
            unset($lote);
        }
        unset($detalle);
        $this->merge(['detalles' => $detalles]);
    }
}
