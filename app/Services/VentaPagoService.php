<?php

namespace App\Services;

use App\Models\TipoPago;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class VentaPagoService
{
    public const MEDIOS = ['EFECTIVO', 'QR'];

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
            $codigo = $this->codigo($tipo);
            if ($codigo === null) {
                continue;
            }
            if (isset($resultado[$codigo])) {
                throw ValidationException::withMessages(['pagos' => 'Hay métodos de pago duplicados. Revisa el catálogo antes de vender.']);
            }
            $resultado[$codigo] = $tipo;
        }
        if (count($resultado) !== 2) {
            throw ValidationException::withMessages(['pagos' => 'Deben estar configurados los métodos Efectivo y QR antes de confirmar ventas.']);
        }
        ksort($resultado, SORT_STRING);

        return $resultado;
    }

    /** Medio de venta que representa el registro, reconocido por su nombre: EFECTIVO, QR o ninguno. */
    public function codigo(TipoPago $tipo): ?string
    {
        $codigo = Str::upper(trim((string) $tipo->nombre));

        return in_array($codigo, self::MEDIOS, true) ? $codigo : null;
    }

    /** @return array<string,array{medio:string,monto:string,referencia_pago:?string}> */
    public function normalizar(array $pagos): array
    {
        $resultado = [];
        foreach ($pagos as $pago) {
            $medio = $pago['medio'] ?? null;
            if (! is_string($medio) || ! in_array($medio, self::MEDIOS, true) || isset($resultado[$medio])) {
                throw ValidationException::withMessages(['pagos' => 'Utiliza Efectivo, QR o una línea de cada uno.']);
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
            if (! isset($catalogo[$codigo]) || $catalogo[$codigo]->estado !== 'ACTIVO') {
                throw ValidationException::withMessages(['pagos' => 'El método de pago seleccionado no está activo.']);
            }
        }
        if ($this->importes->total(array_column($normalizados, 'monto')) !== $total) {
            throw ValidationException::withMessages(['pagos' => 'La suma de los pagos debe coincidir exactamente con el total. No se admiten crédito ni pagos parciales.']);
        }

        return $normalizados;
    }
}
