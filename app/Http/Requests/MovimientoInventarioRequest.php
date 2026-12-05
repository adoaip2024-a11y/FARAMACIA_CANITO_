<?php

namespace App\Http\Requests;

use App\Models\Lote;
use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use Closure;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[FailOnUnknownFields]
class MovimientoInventarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isActive() === true && $this->user()->isAdministrator();
    }

    public function rules(ConversionPresentacionService $conversiones): array
    {
        $cantidad = static function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->cantidadMovimiento($value);
            } catch (ValidationException) {
                $fail('Introduce una cantidad física entera positiva, como máximo 9223372036854775807.');
            }
        };
        $fifo = $this->routeIs('inventario.salidas.store');
        $identificador = static function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->entero($value, $attribute);
            } catch (ValidationException) {
                $fail('Selecciona un identificador entero positivo válido.');
            }
        };

        return [
            'clave_operacion' => ['required', 'string', 'max:150', 'regex:/\A[A-Za-z0-9:_-]+\z/'],
            'id_unidad_comercial' => ['bail', 'required', $identificador,
                Rule::exists(UnidadComercial::class, 'id_unidad_comercial')->where('id_producto', $this->route('producto'))],
            'id_lote' => $fifo ? ['prohibited'] : ['bail', 'required', $identificador, Rule::exists(Lote::class, 'id_lote')->where('id_producto', $this->route('producto'))],
            'cantidad' => ['bail', 'required', $cantidad],
            'motivo' => ['required', 'string', 'max:1000'],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'operacion' => $this->routeIs('inventario.ajustes.store') ? ['required', Rule::in(['ENTRADA', 'SALIDA'])] : ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['motivo', 'observacion'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field)) ?: null]);
            }
        }
    }
}
