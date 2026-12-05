<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Brick\Math\BigInteger;
use Illuminate\Validation\ValidationException;

class ConversionPresentacionService
{
    public const MAXIMO_SIN_SIGNO = '18446744073709551615';

    public const MAXIMO_MOVIMIENTO = '9223372036854775807';

    public function sumar(mixed $saldo, mixed $cantidad): string
    {
        $total = BigInteger::of($this->entero($saldo, 'cantidad', true))->plus($this->entero($cantidad, 'cantidad', true));
        if ($total->isGreaterThan(self::MAXIMO_SIN_SIGNO)) {
            throw ValidationException::withMessages(['cantidad' => 'El saldo supera el rango BIGINT UNSIGNED.']);
        }

        return (string) $total;
    }

    public function restar(mixed $saldo, mixed $cantidad): string
    {
        $total = BigInteger::of($this->entero($saldo, 'cantidad', true))->minus($this->entero($cantidad, 'cantidad', true));
        if ($total->isNegative()) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad supera la existencia física disponible.']);
        }

        return (string) $total;
    }

    public function cantidadMovimiento(mixed $cantidad): string
    {
        $cantidad = $this->entero($cantidad, 'cantidad');
        if (BigInteger::of($cantidad)->isGreaterThan(self::MAXIMO_MOVIMIENTO)) {
            throw ValidationException::withMessages(['cantidad' => 'Una línea de movimiento no puede superar 9223372036854775807 unidades físicas.']);
        }

        return $cantidad;
    }

    public function entero(mixed $valor, string $campo = 'factor_conversion_base', bool $permiteCero = false): string
    {
        if ((! is_int($valor) && ! is_string($valor))
            || preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', (string) $valor) !== 1
            || BigInteger::of($valor)->isGreaterThan(self::MAXIMO_SIN_SIGNO)
            || (! $permiteCero && (string) $valor === '0')) {
            throw ValidationException::withMessages([$campo => 'Introduce un entero positivo dentro del rango BIGINT UNSIGNED.']);
        }

        return (string) $valor;
    }

    public function cantidadBase(mixed $cantidad, mixed $factor): string
    {
        $cantidad = $this->entero($cantidad, 'cantidad', true);
        $factor = $this->entero($factor);
        $resultado = BigInteger::of($cantidad)->multipliedBy($factor);
        if ($resultado->isGreaterThan(self::MAXIMO_SIN_SIGNO)) {
            throw ValidationException::withMessages(['cantidad' => 'La conversión supera el rango de las cantidades base.']);
        }

        return (string) $resultado;
    }

    public function unidadesDestino(mixed $origen, mixed $destino): string
    {
        [$cociente, $resto] = BigInteger::of($this->entero($origen))
            ->quotientAndRemainder($this->entero($destino));
        if (! $resto->isZero() || $cociente->isLessThan(1)) {
            throw ValidationException::withMessages(['factor_conversion_base' => 'El factor debe ser un múltiplo entero positivo del factor de su destino.']);
        }

        return (string) $cociente;
    }

    public function presentacionesParaCubrir(mixed $cantidadDestino, mixed $unidadesPorOrigen): string
    {
        [$cociente, $resto] = BigInteger::of($this->entero($cantidadDestino, 'cantidad'))
            ->quotientAndRemainder($this->entero($unidadesPorOrigen));

        return (string) ($resto->isZero() ? $cociente : $cociente->plus(1));
    }

    /** @param iterable<UnidadComercial> $unidades Instantánea completa, incluida la propuesta, sin modificar los modelos. */
    public function validarCadena(Producto $producto, iterable $unidades): void
    {
        $this->entero($producto->getKey(), 'id_producto');
        $porId = [];
        $bases = 0;
        foreach ($unidades as $unidad) {
            $datos = $unidad->getAttributes();
            if ((string) $unidad->id_producto !== (string) $producto->getKey()) {
                throw ValidationException::withMessages(['id_unidad_fraccionamiento' => 'Todas las presentaciones deben pertenecer al mismo producto.']);
            }
            $id = $unidad->getKey() === null ? 'nueva' : 'u:'.$this->entero($unidad->getKey(), 'id_unidad_comercial');
            if (isset($porId[$id])) {
                throw ValidationException::withMessages(['conversion' => 'La instantánea contiene presentaciones duplicadas.']);
            }
            $factor = $this->entero($datos['factor_conversion_base'] ?? null);
            if (! in_array($datos['es_unidad_base'] ?? null, [0, 1, false, true, '0', '1'], true)) {
                throw ValidationException::withMessages(['conversion' => 'La identificación de la unidad base es inválida.']);
            }
            if ($unidad->es_unidad_base) {
                $bases++;
                if ($factor !== '1' || $unidad->id_unidad_fraccionamiento !== null) {
                    throw ValidationException::withMessages(['conversion' => 'La unidad base debe tener factor 1 y destino NULL.']);
                }
                if ($producto->estado === Producto::ACTIVE_STATUS && $unidad->estado !== UnidadComercial::ACTIVE_STATUS) {
                    throw ValidationException::withMessages(['estado' => 'La unidad base de un producto activo debe permanecer activa.']);
                }
            } elseif ($unidad->id_unidad_fraccionamiento === null) {
                throw ValidationException::withMessages(['id_unidad_fraccionamiento' => 'Toda presentación adicional necesita un destino inmediato.']);
            }
            $porId[$id] = $unidad;
        }
        if ($bases !== 1) {
            throw ValidationException::withMessages(['conversion' => 'El producto debe conservar exactamente una unidad base.']);
        }
        foreach ($porId as $id => $unidad) {
            $visitadas = [];
            $actual = $id;
            while (true) {
                if (isset($visitadas[$actual])) {
                    throw ValidationException::withMessages(['id_unidad_fraccionamiento' => 'La cadena de fraccionamiento contiene una autorreferencia o un ciclo.']);
                }
                $visitadas[$actual] = true;
                $origen = $porId[$actual];
                if ($origen->es_unidad_base) {
                    break;
                }
                $destino = 'u:'.$this->entero($origen->id_unidad_fraccionamiento, 'id_unidad_fraccionamiento');
                if (! isset($porId[$destino])) {
                    throw ValidationException::withMessages(['id_unidad_fraccionamiento' => 'El destino debe existir y pertenecer al producto.']);
                }
                $this->unidadesDestino($origen->getAttributes()['factor_conversion_base'], $porId[$destino]->getAttributes()['factor_conversion_base']);
                $actual = $destino;
            }
        }
    }
}
