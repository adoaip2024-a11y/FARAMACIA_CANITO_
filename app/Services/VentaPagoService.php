<?php

namespace App\Services;

use App\Models\TipoPago;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Cobro de las ventas con los métodos registrados en Métodos de pago. Cada método se reconoce por su nombre
 * normalizado (mayúsculas y espacios simples): EFECTIVO, QR, TARJETA… Una venta se paga con uno o con dos métodos
 * distintos y activos, por el total exacto: sin pagos parciales ni crédito.
 */
class VentaPagoService
{
    public const EFECTIVO = 'EFECTIVO';

    public const MAXIMO_LINEAS = 2;

    /** Nombres de los métodos que ya existían antes de poder agregarlos desde la pantalla. */
    public const ETIQUETAS = ['EFECTIVO' => 'Efectivo', 'QR' => 'QR'];

    public function __construct(private readonly ImporteCompraService $importes) {}

    /** @return array<string,TipoPago> */
    public function catalogo(bool $bloquear = false): array
    {
        $query = TipoPago::query()->orderBy('id_tipo_pago');
        if ($bloquear) {
            if ((new TipoPago)->getConnection()->transactionLevel() === 0) {
                throw new LogicException('El catálogo de pagos se bloquea dentro de la transacción de venta.');
            }
            $query->lockForUpdate();
        }

        return $this->mapear($query->get());
    }

    /** @param iterable<TipoPago> $tipos
     * @return array<string,TipoPago>
     */
    public function mapear(iterable $tipos): array
    {
        $resultado = [];
        foreach ($tipos as $tipo) {
            $codigo = self::codigo($tipo);
            if ($codigo === null) {
                continue;
            }
            if (isset($resultado[$codigo])) {
                throw ValidationException::withMessages(['pagos' => 'Hay métodos de pago duplicados. Revísalos en Métodos de pago antes de vender.']);
            }
            $resultado[$codigo] = $tipo;
        }
        if ($resultado === []) {
            throw ValidationException::withMessages(['pagos' => 'No hay métodos de pago registrados. Agrega al menos uno en Métodos de pago antes de vender.']);
        }
        uksort($resultado, static fn (string $a, string $b): int => [$a !== self::EFECTIVO, $a] <=> [$b !== self::EFECTIVO, $b]);

        return $resultado;
    }

    /** Código con el que la venta reconoce el método: su nombre en mayúsculas y con espacios simples. */
    public static function codigo(TipoPago $tipo): ?string
    {
        return self::normalizarCodigo((string) $tipo->nombre);
    }

    public static function normalizarCodigo(string $nombre): ?string
    {
        $codigo = Str::upper(Str::squish($nombre));

        return $codigo === '' ? null : $codigo;
    }

    /** Nombre para mostrar: Efectivo y QR conservan su forma habitual; el resto, tal como se registró. */
    public static function etiqueta(TipoPago $tipo): string
    {
        return self::ETIQUETAS[self::codigo($tipo)] ?? Str::squish((string) $tipo->nombre);
    }

    /** @return array<string,array{medio:string,monto:string,referencia_pago:?string}> */
    public function normalizar(array $pagos): array
    {
        if (count($pagos) > self::MAXIMO_LINEAS) {
            throw ValidationException::withMessages(['pagos' => 'Utiliza uno o dos métodos de pago distintos.']);
        }
        $resultado = [];
        foreach ($pagos as $pago) {
            $medio = is_array($pago) && is_string($pago['medio'] ?? null) ? self::normalizarCodigo($pago['medio']) : null;
            if ($medio === null || mb_strlen($medio) > 255 || isset($resultado[$medio])) {
                throw ValidationException::withMessages(['pagos' => 'Utiliza uno o dos métodos de pago distintos.']);
            }
            $monto = $this->importes->importe($pago['monto'] ?? null, 'pagos');
            if ($monto === '0.0000') {
                throw ValidationException::withMessages(['pagos' => 'Cada pago debe tener un monto positivo.']);
            }
            $referencia = trim($pago['referencia_pago'] ?? '');
            if (mb_strlen($referencia) > 255) {
                throw ValidationException::withMessages(['pagos' => 'La referencia admite hasta 255 caracteres.']);
            }
            $resultado[$medio] = ['medio' => $medio, 'monto' => $monto, 'referencia_pago' => $referencia === '' ? null : $referencia];
        }
        if ($resultado === []) {
            throw ValidationException::withMessages(['pagos' => 'Registra el pago completo de la venta.']);
        }
        ksort($resultado, SORT_STRING);

        return $resultado;
    }

    /** @param array<string,TipoPago> $catalogo */
    public function validar(array $pagos, string $total, array $catalogo): array
    {
        $normalizados = $this->normalizar($pagos);
        foreach ($normalizados as $codigo => $pago) {
            if (! isset($catalogo[$codigo]) || $catalogo[$codigo]->estado !== TipoPago::ACTIVE_STATUS) {
                throw ValidationException::withMessages(['pagos' => 'El método de pago seleccionado no está activo.']);
            }
        }
        if ($this->importes->total(array_column($normalizados, 'monto')) !== $total) {
            throw ValidationException::withMessages(['pagos' => 'La suma de los pagos debe coincidir exactamente con el total. No se admiten crédito ni pagos parciales.']);
        }

        return $normalizados;
    }
}
