<?php

namespace App\Http\Requests;

use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use Closure;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[FailOnUnknownFields]
class RegistrarLoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isActive() === true && $this->user()->isAdministrator();
    }

    public function rules(ConversionPresentacionService $conversiones): array
    {
        $entero = static function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->entero($value, $attribute, str_ends_with($attribute, '.cantidad'));
            } catch (ValidationException) {
                $fail('Introduce una cantidad entera dentro del rango permitido.');
            }
        };

        return [
            'clave_operacion' => ['required', 'string', 'max:150', 'regex:/\A[A-Za-z0-9:_-]+\z/'],
            'codigo_lote' => ['required', 'string', 'max:255'],
            'fecha_fabricacion' => ['nullable', 'date_format:Y-m-d'],
            'fecha_vencimiento' => ['nullable', 'date_format:Y-m-d'],
            'id_posicion' => ['bail', 'required', $entero],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'presentaciones' => ['required', 'array', 'min:1', 'max:100'],
            'presentaciones.*' => ['required', 'array:id_unidad_comercial,cantidad'],
            'presentaciones.*.id_unidad_comercial' => ['bail', 'required', $entero,
                Rule::exists(UnidadComercial::class, 'id_unidad_comercial')->where('id_producto', $this->route('producto'))],
            'presentaciones.*.cantidad' => ['bail', 'required', $entero],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['codigo_lote', 'observacion'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field)) ?: null]);
            }
        }
    }

    protected function getRedirectUrl(): string
    {
        return route('inventario.lotes.create', ['producto' => $this->route('producto')]);
    }
}
