<?php

namespace App\Http\Requests;

use App\Models\Categoria;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Umedida;
use App\Models\UnidadComercial;
use App\Rules\EnteroSinSigno;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

#[FailOnUnknownFields]
class GuardarProductoRequest extends FormRequest
{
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
        $descripcion = ['nullable', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 65535) {
                $fail('La descripción no puede superar los 65535 bytes de su columna TEXT.');
            }
        }];
        $rules = [
            'nombre' => ['bail', 'required', 'string', 'max:255'],
            'concentracion' => ['bail', 'required', 'string', 'max:255'],
            'contenido' => ['bail', 'required', 'string', 'max:255'],
            'descripcion' => $descripcion,
            'estado' => ['required', Rule::in([Producto::ACTIVE_STATUS, Producto::INACTIVE_STATUS])],
            'stock_minimo' => ['bail', 'required', new EnteroSinSigno],
            'requiere_vencimiento' => ['required', 'boolean'],
            'id_categoria' => ['bail', 'required', 'integer', 'min:1', Rule::exists(Categoria::class, 'id_categoria')],
            'id_forma_farmaceutica' => ['bail', 'required', 'integer', 'min:1', Rule::exists(FormaFarmaceutica::class, 'id_forma_farmaceutica')],
            'id_medida' => ['bail', 'required', 'integer', 'min:1', Rule::exists(Umedida::class, 'id_medida')],
        ];

        if ($this->isMethod('POST')) {
            $rules += [
                'base' => ['required', 'array:nombre,sigla,descripcion,cod_barra'],
                'base.nombre' => ['bail', 'required', 'string', 'max:255'],
                'base.sigla' => ['bail', 'required', 'string', 'max:255'],
                'base.descripcion' => $descripcion,
                'base.cod_barra' => ['bail', 'nullable', 'string', 'max:255', Rule::unique(UnidadComercial::class, 'cod_barra')],
                'empaque' => ['sometimes', 'array:tipo,unidades_por_caja,blisteres_por_caja,unidades_por_blister'],
                'empaque.tipo' => ['nullable', Rule::in(['caja', 'caja_blister'])],
                'empaque.unidades_por_caja' => ['bail', 'required_if:empaque.tipo,caja', 'prohibited_unless:empaque.tipo,caja', 'nullable', 'regex:/\A[1-9][0-9]{0,19}\z/'],
                'empaque.blisteres_por_caja' => ['bail', 'required_if:empaque.tipo,caja_blister', 'prohibited_unless:empaque.tipo,caja_blister', 'nullable', 'regex:/\A[1-9][0-9]{0,19}\z/'],
                'empaque.unidades_por_blister' => ['bail', 'required_if:empaque.tipo,caja_blister', 'prohibited_unless:empaque.tipo,caja_blister', 'nullable', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            ];
        } else {
            $rules['base'] = ['prohibited'];
            $rules['empaque'] = ['prohibited'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'max.string' => 'El campo :attribute no debe superar los :max caracteres.',
            'integer' => 'Selecciona un identificador entero válido para :attribute.',
            'min.numeric' => 'Selecciona un identificador válido para :attribute.',
            'exists' => 'La opción seleccionada para :attribute no existe.',
            'estado.in' => 'El estado debe ser ACTIVO o INACTIVO.',
            'requiere_vencimiento.boolean' => 'Indica si el producto requiere vencimiento.',
            'base.array' => 'La unidad base solo admite nombre, sigla, descripción y código de barras.',
            'base.prohibited' => 'La edición del producto no permite modificar su unidad base.',
            'base.cod_barra.unique' => 'Este código de barras ya pertenece a una presentación comercial.',
            'empaque.*.required_if' => 'Completa el campo :attribute para el empaque seleccionado.',
            'empaque.*.prohibited_unless' => 'El campo :attribute no se usa con el empaque seleccionado.',
            'empaque.*.regex' => 'Introduce un número entero positivo en :attribute.',
            'empaque.tipo.in' => 'Selecciona un tipo de empaque válido.',
            'empaque.prohibited' => 'Las presentaciones existentes se editan desde la ficha del producto.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'nombre' => 'nombre', 'concentracion' => 'concentración', 'contenido' => 'contenido',
            'descripcion' => 'descripción', 'estado' => 'estado', 'stock_minimo' => 'stock mínimo',
            'requiere_vencimiento' => 'vencimiento requerido', 'id_categoria' => 'categoría',
            'id_forma_farmaceutica' => 'forma farmacéutica', 'id_medida' => 'unidad de medida',
            'base' => 'unidad base', 'base.nombre' => 'nombre de la unidad base',
            'base.sigla' => 'sigla de la unidad base', 'base.cod_barra' => 'código de barras',
            'empaque.unidades_por_caja' => 'unidades por caja',
            'empaque.blisteres_por_caja' => 'blísteres por caja',
            'empaque.unidades_por_blister' => 'unidades por blíster',
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];
        foreach (['nombre', 'concentracion', 'contenido', 'descripcion'] as $field) {
            if (is_string($this->input($field))) {
                $normalized[$field] = trim($this->input($field));
                if ($field === 'descripcion' && $normalized[$field] === '') {
                    $normalized[$field] = null;
                }
            }
        }
        if (is_array($this->input('base'))) {
            $base = $this->input('base');
            foreach (['nombre', 'sigla', 'descripcion', 'cod_barra'] as $field) {
                if (isset($base[$field]) && is_string($base[$field])) {
                    $base[$field] = trim($base[$field]);
                    if (in_array($field, ['descripcion', 'cod_barra'], true) && $base[$field] === '') {
                        $base[$field] = null;
                    }
                }
            }
            $normalized['base'] = $base;
        }
        $this->merge($normalized);
    }

    protected function getRedirectUrl(): string
    {
        return $this->isMethod('POST')
            ? route('catalogo.productos.create')
            : route('catalogo.productos.edit', ['producto' => $this->route('producto')]);
    }
}
