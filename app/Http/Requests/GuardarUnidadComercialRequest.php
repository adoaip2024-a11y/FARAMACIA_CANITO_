<?php

namespace App\Http\Requests;

use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use App\Services\PoliticaPresentacionAprobacionService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[FailOnUnknownFields]
class GuardarUnidadComercialRequest extends FormRequest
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
        $entero = static function (string $attribute, mixed $value, Closure $fail) use ($conversiones): void {
            try {
                $conversiones->entero($value, $attribute);
            } catch (ValidationException) {
                $fail('Introduce un entero positivo dentro del rango BIGINT UNSIGNED.');
            }
        };
        $rules = [
            'nombre' => ['bail', 'required', 'string', 'max:255'],
            'sigla' => ['bail', 'required', 'string', 'max:255'],
            'descripcion' => ['nullable', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 65535) {
                    $fail('La descripción no puede superar los 65535 bytes de su columna TEXT.');
                }
            }],
            'factor_conversion_base' => ['bail', 'required', $entero],
            'id_unidad_fraccionamiento' => ['bail', $this->isMethod('POST') ? 'required' : 'nullable', $entero,
                Rule::exists(UnidadComercial::class, 'id_unidad_comercial')->where('id_producto', $this->route('producto'))],
            'cod_barra' => ['bail', 'nullable', 'string', 'max:255', Rule::unique(UnidadComercial::class, 'cod_barra')
                ->ignore($this->isMethod('PATCH') ? $this->route('unidad') : null, 'id_unidad_comercial')],
            'precio_venta' => ['nullable', static function (string $attribute, mixed $value, Closure $fail): void {
                if ((! is_int($value) && ! is_string($value))
                    || preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?\z/', (string) $value) !== 1) {
                    $fail('El precio admite hasta catorce dígitos enteros y cuatro decimales, sin exponentes ni valores negativos.');
                }
            }],
        ];
        if ($this->isMethod('POST')) {
            return $rules + ['estado' => ['prohibited'], 'habilitada_compra' => ['prohibited'], 'habilitada_venta' => ['prohibited'],
                'tipo_envase_primario' => ['prohibited']];
        }

        return $rules + [
            'calcular_precios' => ['sometimes', 'boolean'],
            'estado' => ['required', Rule::in([UnidadComercial::ACTIVE_STATUS, UnidadComercial::INACTIVE_STATUS])],
            'habilitada_compra' => ['required', 'boolean'],
            'habilitada_venta' => ['required', 'boolean'],
            'tipo_envase_primario' => ['nullable', Rule::in(PoliticaPresentacionAprobacionService::ENVASES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'max.string' => 'El campo :attribute no puede superar los :max caracteres.',
            'exists' => 'El destino debe existir y pertenecer al producto administrado.',
            'cod_barra.unique' => 'Este código de barras ya pertenece a otra presentación.',
            'estado.in' => 'El estado debe ser ACTIVO o INACTIVO.',
            'tipo_envase_primario.in' => 'Elige un tipo de envase primario de la lista.',
            'prohibited' => 'Las presentaciones nuevas se registran inactivas y sin habilitaciones comerciales.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $datos = [];
        foreach (['nombre', 'sigla', 'descripcion', 'cod_barra'] as $campo) {
            if (is_string($this->input($campo))) {
                $datos[$campo] = trim($this->input($campo));
                if (in_array($campo, ['descripcion', 'cod_barra'], true) && $datos[$campo] === '') {
                    $datos[$campo] = null;
                }
            }
        }
        $this->merge($datos);
    }

    protected function getRedirectUrl(): string
    {
        return $this->isMethod('POST')
            ? route('catalogo.unidades.create', ['producto' => $this->route('producto')])
            : route('catalogo.unidades.edit', ['producto' => $this->route('producto'), 'unidad' => $this->route('unidad')]);
    }
}
