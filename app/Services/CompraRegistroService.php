<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\UnidadComercial;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class CompraRegistroService
{
    public function __construct(
        private readonly ConversionPresentacionService $conversiones,
        private readonly ImporteCompraService $importes,
        private readonly CompraConsultaService $consulta,
    ) {}

    /** @param array{fecha:string,nro_documento:string,id_proveedor:int|string,detalles:list<array{id_unidad_comercial:int|string,cantidad:mixed,costo_unitario:mixed}>} $datos */
    public function registrar(array $datos, User $actor): Compra
    {
        $this->autorizar($actor, $datos);
        $db = (new Compra)->getConnection();

        return $this->conDocumentoUnico(fn (): Compra => $db->transaction(function () use ($datos, $actor, $db): Compra {
            $lineas = $this->lineas($datos, $db);
            $compra = new Compra;
            $compra->setConnection($db->getName());
            $compra->estado = 'BORRADOR';
            $compra->id_usuario = $actor->getKey();
            $this->guardarDocumento($compra, $datos, $lineas, $db);

            return $compra;
        }));
    }

    /**
     * Corrige una compra que sigue en BORRADOR: reemplaza cabecera y detalles con las mismas reglas del registro.
     *
     * @param  array{fecha:string,nro_documento:string,id_proveedor:int|string,detalles:list<array{id_unidad_comercial:int|string,cantidad:mixed,costo_unitario:mixed}>}  $datos
     */
    public function actualizar(int|string $id, array $datos, User $actor): Compra
    {
        $this->autorizar($actor, $datos);
        $db = (new Compra)->getConnection();

        return $this->conDocumentoUnico(fn (): Compra => $db->transaction(function () use ($id, $datos, $db): Compra {
            $compra = $this->borradorBloqueado($id, $db, 'editar');
            $lineas = $this->lineas($datos, $db);
            DetalleCompra::query()->where('id_compra', $compra->getKey())->delete();
            $this->guardarDocumento($compra, $datos, $lineas, $db);

            return $compra;
        }));
    }

    /** Elimina una compra en BORRADOR. Nunca toca una compra recibida, porque esa ya movió inventario. */
    public function eliminar(int|string $id, User $actor): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
        $db = (new Compra)->getConnection();
        $db->transaction(function () use ($id, $db): void {
            $compra = $this->borradorBloqueado($id, $db, 'eliminar');
            DetalleCompra::query()->where('id_compra', $compra->getKey())->delete();
            if (! $compra->delete()) {
                throw ValidationException::withMessages(['compra' => 'No se pudo eliminar la compra.']);
            }
        });
    }

    private function autorizar(User $actor, array $datos): void
    {
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
        if (($datos['detalles'] ?? []) === []) {
            throw ValidationException::withMessages(['detalles' => 'La compra debe tener al menos un detalle.']);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operacion
     * @return T
     */
    private function conDocumentoUnico(callable $operacion): mixed
    {
        try {
            return $operacion();
        } catch (UniqueConstraintViolationException $error) {
            if ($error->index === 'uq_compra_documento' || $error->columns === ['id_proveedor', 'nro_documento']) {
                throw ValidationException::withMessages(['nro_documento' => 'Ya existe este documento completo para el proveedor seleccionado.']);
            }
            throw $error;
        }
    }

    private function borradorBloqueado(int|string $id, Connection $db, string $accion): Compra
    {
        $compra = Compra::query()->lockForUpdate()->findOrFail($id);
        if ($compra->estado !== 'BORRADOR') {
            throw ValidationException::withMessages(['compra' => 'Solo se puede '.$accion.' una compra en BORRADOR. Esta compra está '.$compra->estado.'.']);
        }
        $detalles = $db->table('detalle_compra')->where('id_compra', $compra->getKey())->pluck('id_detalle_compra')->all();
        if ($db->table('movimiento_presentacion')->where('id_compra', $compra->getKey())->exists()
            || ($detalles !== [] && $db->table('lote')->whereIn('id_detalle_compra', $detalles)->exists())) {
            throw ValidationException::withMessages(['compra' => 'Esta compra ya tiene lotes o movimientos de inventario. No se puede '.$accion.'.']);
        }

        return $compra;
    }

    /** @return list<array{id_unidad_comercial:mixed,cantidad:string,costo_unitario:string,subtotal:string}> */
    private function lineas(array $datos, Connection $db): array
    {
        if (Proveedor::query()->lockForUpdate()->find($datos['id_proveedor']) === null) {
            throw ValidationException::withMessages(['id_proveedor' => 'El proveedor seleccionado no existe.']);
        }
        $ids = array_column($datos['detalles'], 'id_unidad_comercial');
        $unidades = UnidadComercial::query()->whereIn('id_unidad_comercial', $ids)->get()->keyBy('id_unidad_comercial');
        $productos = Producto::query()->whereIn('id_producto', $unidades->pluck('id_producto')->unique()->all())
            ->orderBy('id_producto')->lockForUpdate()->get()->keyBy('id_producto');
        foreach ($productos as $producto) {
            $producto->setRelation('unidadesComerciales', $producto->unidadesComerciales()->orderBy('id_unidad_comercial')->lockForUpdate()->get());
            $this->conversiones->validarCadena($producto, $producto->unidadesComerciales);
        }
        $lineas = [];
        foreach ($datos['detalles'] as $indice => $fila) {
            $preliminar = $unidades->get($fila['id_unidad_comercial']);
            $producto = $preliminar === null ? null : $productos->get($preliminar->id_producto);
            $unidad = $producto?->unidadesComerciales->firstWhere('id_unidad_comercial', $fila['id_unidad_comercial']);
            if ($unidad === null) {
                throw ValidationException::withMessages(['detalles.'.$indice.'.id_unidad_comercial' => 'La presentación seleccionada no existe.']);
            }
            $this->consulta->validarPresentacion($producto, $unidad);
            $cantidad = $this->conversiones->entero($fila['cantidad'], 'cantidad');
            $this->conversiones->cantidadBase($cantidad, $unidad->factor_conversion_base);
            $lineas[] = ['id_unidad_comercial' => $unidad->getKey(), 'cantidad' => $cantidad,
                'costo_unitario' => $this->importes->importe($fila['costo_unitario']),
                'subtotal' => $this->importes->subtotal($cantidad, $fila['costo_unitario'])];
        }

        return $lineas;
    }

    /** @param list<array{id_unidad_comercial:mixed,cantidad:string,costo_unitario:string,subtotal:string}> $lineas */
    private function guardarDocumento(Compra $compra, array $datos, array $lineas, Connection $db): void
    {
        $compra->fill(['fecha' => $datos['fecha'], 'nro_documento' => trim($datos['nro_documento']), 'id_proveedor' => $datos['id_proveedor']]);
        $compra->monto_total = $this->importes->total(array_column($lineas, 'subtotal'));
        if (! $compra->save()) {
            throw ValidationException::withMessages(['guardar' => 'No se pudo guardar la compra.']);
        }
        foreach ($lineas as $fila) {
            $detalle = new DetalleCompra;
            $detalle->setConnection($db->getName());
            foreach ($fila + ['id_compra' => $compra->getKey()] as $campo => $valor) {
                $detalle->{$campo} = $valor;
            }
            if (! $detalle->save()) {
                throw ValidationException::withMessages(['guardar' => 'No se pudo guardar el detalle.']);
            }
        }
    }
}
