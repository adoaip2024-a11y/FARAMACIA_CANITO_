<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\UnidadComercial;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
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
        if (! $actor->isActive() || ! $actor->isAdministrator()) {
            throw new AuthorizationException;
        }
        if (($datos['detalles'] ?? []) === []) {
            throw ValidationException::withMessages(['detalles' => 'La compra debe tener al menos un detalle.']);
        }
        $db = (new Compra)->getConnection();
        try {
            return $db->transaction(function () use ($datos, $actor, $db): Compra {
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
                $compra = new Compra;
                $compra->setConnection($db->getName());
                $compra->fill(['fecha' => $datos['fecha'], 'nro_documento' => trim($datos['nro_documento']), 'id_proveedor' => $datos['id_proveedor']]);
                $compra->estado = 'BORRADOR';
                $compra->id_usuario = $actor->getKey();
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

                return $compra;
            });
        } catch (UniqueConstraintViolationException $error) {
            if ($error->index === 'uq_compra_documento') {
                throw ValidationException::withMessages(['nro_documento' => 'Ya existe este documento completo para el proveedor seleccionado.']);
            }
            throw $error;
        }
    }
}
