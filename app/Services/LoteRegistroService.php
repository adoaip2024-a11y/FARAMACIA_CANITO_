<?php

namespace App\Services;

use App\Models\Lote;
use App\Models\Producto;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use LogicException;

class LoteRegistroService
{
    public function __construct(
        private readonly ConversionPresentacionService $conversiones,
        private readonly InventarioMatrizService $matriz,
        private readonly InventarioMovimientoService $movimientos,
    ) {}

    public function registrar(int|string $producto, array $datos, User $usuario): object
    {
        [$codigo, $fabricacion, $vencimiento, $posicion] = $this->identificacion($datos);
        $cantidades = [];
        foreach ($datos['presentaciones'] ?? [] as $fila) {
            $unidad = $this->conversiones->entero($fila['id_unidad_comercial'] ?? null, 'id_unidad_comercial');
            if (array_key_exists($unidad, $cantidades)) {
                throw ValidationException::withMessages(['presentaciones' => 'No repitas una presentación en el inventario inicial.']);
            }
            $cantidad = $this->conversiones->entero($fila['cantidad'] ?? null, 'cantidad', true);
            if ($cantidad !== '0') {
                $this->conversiones->cantidadMovimiento($cantidad);
            }
            $cantidades[$unidad] = $cantidad;
        }
        if ($cantidades === [] || count(array_filter($cantidades, static fn (string $q): bool => $q !== '0')) === 0) {
            throw ValidationException::withMessages(['presentaciones' => 'Registra al menos una cantidad física positiva.']);
        }
        $observacion = $this->movimientos->observacion($datos);
        $clave = $datos['clave_operacion'];

        return $this->movimientos->ejecutar($producto, $clave, $usuario,
            function (object $m, Producto $p) use ($codigo, $fabricacion, $vencimiento, $posicion, $cantidades, $observacion): bool {
                if (! $this->movimientos->coincideCabecera($m, 'INGRESO', 'INVENTARIO_INICIAL', $observacion)) {
                    return false;
                }
                $filas = $this->movimientos->filas($m);
                $ids = array_unique(array_map(static fn (object $f): string => (string) $f->id_lote, $filas));
                if (count($ids) !== 1) {
                    return false;
                }
                $lote = $p->getConnection()->table('lote')->where('id_lote', reset($ids))->first();
                if ($lote === null || $lote->id_detalle_compra !== null || $lote->codigo_lote !== $codigo
                    || $lote->fecha_fabricacion !== $fabricacion || $lote->fecha_vencimiento !== $vencimiento
                    || (string) $lote->id_posicion !== $posicion) {
                    return false;
                }
                $esperadas = [];
                foreach ($cantidades as $unidad => $cantidad) {
                    if ($cantidad !== '0') {
                        $esperadas[] = ['id_lote' => (string) $lote->id_lote, 'id_unidad_comercial' => (string) $unidad, 'cantidad' => $cantidad];
                    }
                }

                return $this->movimientos->coincideFilas($m, $p, $esperadas, false);
            },
            function (Producto $p) use ($datos, $cantidades, $observacion, $clave, $usuario): object {
                $unidades = $p->unidadesComerciales()->get()->keyBy('id_unidad_comercial');
                $total = '0';
                foreach ($cantidades as $id => $cantidad) {
                    $unidad = $unidades->get($id);
                    if ($unidad === null) {
                        throw ValidationException::withMessages(['presentaciones' => 'Todas las presentaciones deben pertenecer al producto.']);
                    }
                    $total = $this->conversiones->sumar($total, $this->conversiones->cantidadBase($cantidad, $unidad->factor_conversion_base));
                }
                $lote = $this->crearPendiente($p, $datos, $total);
                $filas = [];
                foreach ($cantidades as $id => $cantidad) {
                    if ($cantidad !== '0') {
                        $filas[] = ['id_lote' => (string) $lote->getKey(), 'id_unidad_comercial' => (string) $id, 'cantidad' => $cantidad];
                    }
                }

                return $this->movimientos->documentar($p, 'INGRESO', $clave, $usuario, $filas, 'INVENTARIO_INICIAL', $observacion, true);
            },
        );
    }

    /** @param array{codigo_lote:string,fecha_fabricacion?:?string,fecha_vencimiento?:?string,id_posicion:int|string} $datos */
    public function crearPendiente(Producto $producto, array $datos, mixed $cantidadBase, int|string|null $detalleCompra = null, bool $exigirVigente = false): Lote
    {
        $db = $producto->getConnection();
        if ($db->transactionLevel() === 0) {
            throw new LogicException('El lote debe registrarse dentro de la transacción de su origen documental.');
        }
        [$codigo, $fabricacion, $vencimiento, $posicion] = $this->identificacion($datos);
        if ($producto->requiere_vencimiento && $vencimiento === null) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'El producto requiere una fecha de vencimiento.']);
        }
        if ($exigirVigente && $vencimiento !== null && $vencimiento < CarbonImmutable::now('America/La_Paz')->toDateString()) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'No se puede recibir una compra con lotes vencidos.']);
        }
        if (! $db->table('posicion')->where('id_posicion', $posicion)->exists()) {
            throw ValidationException::withMessages(['id_posicion' => 'La posición seleccionada no existe.']);
        }
        if ($detalleCompra !== null && ! $db->table('detalle_compra as d')->join('unidad_comercial as u', 'u.id_unidad_comercial', '=', 'd.id_unidad_comercial')
            ->where('d.id_detalle_compra', $detalleCompra)->where('u.id_producto', $producto->getKey())->exists()) {
            throw ValidationException::withMessages(['id_detalle_compra' => 'El detalle de compra y el lote no corresponden al mismo producto.']);
        }
        $lote = new Lote;
        $lote->setConnection($producto->getConnectionName());
        foreach (['codigo_lote' => $codigo, 'fecha_fabricacion' => $fabricacion, 'fecha_vencimiento' => $vencimiento,
            'cantidad_inicial' => $this->conversiones->entero($cantidadBase, 'cantidad_inicial'), 'cantidad_disponible' => '0', 'estado' => 'PENDIENTE',
            'id_detalle_compra' => $detalleCompra, 'id_posicion' => $posicion, 'id_producto' => $producto->getKey()] as $campo => $valor) {
            $lote->{$campo} = $valor;
        }
        if (! $lote->save()) {
            throw ValidationException::withMessages(['guardar' => 'No se pudo registrar el lote.']);
        }
        $this->matriz->asegurar($producto);

        return $lote;
    }

    /** @return array{string,?string,?string,string} */
    public function identificacion(array $datos): array
    {
        $codigo = trim($datos['codigo_lote'] ?? '');
        if ($codigo === '' || mb_strlen($codigo) > 255) {
            throw ValidationException::withMessages(['codigo_lote' => 'Introduce un código de lote de hasta 255 caracteres.']);
        }
        $fabricacion = $this->fecha($datos['fecha_fabricacion'] ?? null);
        $vencimiento = $this->fecha($datos['fecha_vencimiento'] ?? null);
        if ($fabricacion !== null && $vencimiento !== null && $fabricacion > $vencimiento) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'El vencimiento no puede ser anterior a la fabricación.']);
        }

        return [$codigo, $fabricacion, $vencimiento, $this->conversiones->entero($datos['id_posicion'] ?? null, 'id_posicion')];
    }

    private function fecha(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! is_string($valor) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $valor) !== 1) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'Introduce fechas válidas en formato YYYY-MM-DD.']);
        }
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
        if ($fecha === false || $fecha->format('Y-m-d') !== $valor) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'La fecha indicada no existe.']);
        }

        return $valor;
    }
}
