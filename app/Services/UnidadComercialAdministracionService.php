<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class UnidadComercialAdministracionService
{
    private const CAMPOS = ['nombre', 'sigla', 'descripcion', 'cod_barra', 'precio_venta', 'factor_conversion_base', 'id_unidad_fraccionamiento'];

    public function __construct(
        private readonly ConversionPresentacionService $conversiones,
        private readonly UnidadComercialHistorialService $historial,
        private readonly PoliticaPresentacionService $politica,
    ) {}

    /** @param array<string, mixed> $datos Valores validados por GuardarUnidadComercialRequest. */
    public function registrar(int|string $idProducto, array $datos): UnidadComercial
    {
        return $this->guardar($idProducto, null, $datos);
    }

    /** @param array<string, mixed> $datos Valores validados por GuardarUnidadComercialRequest. */
    public function actualizar(int|string $idProducto, int|string $idUnidad, array $datos): UnidadComercial
    {
        return $this->guardar($idProducto, $idUnidad, $datos);
    }

    /**
     * Al activar o habilitar con un tipo de envase elegido, la aprobación de la presentación se registra en el mismo guardado:
     * primero se valida como si ya estuviera aprobada y, si todo es correcto, se guarda antes de confirmar la transacción.
     *
     * @param  array<string, mixed>  $datos
     */
    private function guardar(int|string $idProducto, int|string|null $idUnidad, array $datos): UnidadComercial
    {
        $connection = (new Producto)->getConnection();
        try {
            return $connection->transaction(function () use ($connection, $idProducto, $idUnidad, $datos): UnidadComercial {
                $producto = $this->bloquearProducto($connection->getName(), $idProducto);
                $unidades = $this->bloquearUnidades($producto);
                $actual = $idUnidad === null ? null : $unidades->first(static fn (UnidadComercial $unidad): bool => (string) $unidad->getKey() === (string) $idUnidad);
                if ($idUnidad !== null && $actual === null) {
                    throw (new ModelNotFoundException)->setModel(UnidadComercial::class, [$idUnidad]);
                }
                $propuesta = $actual === null ? new UnidadComercial : clone $actual;
                $propuesta->setConnection($connection->getName());
                $propuesta->fill(Arr::only($datos, self::CAMPOS));
                $propuesta->factor_conversion_base = $this->conversiones->entero($datos['factor_conversion_base'] ?? null);
                if ($actual === null) {
                    $propuesta->producto()->associate($producto);
                    $propuesta->es_unidad_base = false;
                    $propuesta->estado = UnidadComercial::INACTIVE_STATUS;
                    $propuesta->habilitada_compra = false;
                    $propuesta->habilitada_venta = false;
                } else {
                    $propuesta->fill(Arr::only($datos, ['estado', 'habilitada_compra', 'habilitada_venta']));
                }
                $aprobacion = $actual === null ? null : $this->aprobacion($producto, $actual, $propuesta, $unidades, $datos['tipo_envase_primario'] ?? null);
                $validar = function () use ($producto, $actual, $propuesta, $unidades): void {
                    if ($actual !== null) {
                        $this->historial->validarCambios($producto, $actual, $propuesta, $unidades);
                    }
                    $this->validarPrecio($propuesta);
                    $instantanea = $unidades->filter(static fn (UnidadComercial $unidad): bool => $actual === null || (string) $unidad->getKey() !== (string) $actual->getKey())->push($propuesta);
                    $this->conversiones->validarCadena($producto, $instantanea);
                    $this->validarDestinosActivos($instantanea);
                    $base = $instantanea->firstWhere('es_unidad_base', true);
                    if ($actual !== null && $this->politica->clasificacion($producto, $actual, $base) !== null
                        && $this->politica->clasificacion($producto, $propuesta, $base) === null) {
                        throw ValidationException::withMessages(['tipo_envase_primario' => 'Este cambio invalida la aprobación de la presentación. Elige su tipo de envase primario para volver a aprobarla.']);
                    }
                };
                $aprobacion === null ? $validar() : $this->almacen()->simular($aprobacion, $validar);
                if ($datos['calcular_precios'] ?? false) {
                    $this->calcularPrecios($propuesta, $unidades);
                }
                $this->persistir($propuesta);
                if ($aprobacion !== null) {
                    $this->almacen()->guardar($aprobacion);
                }

                return $propuesta;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index === 'uq_uc_cod_barra') {
                throw ValidationException::withMessages(['cod_barra' => 'Este código de barras ya pertenece a otra presentación.']);
            }
            throw $exception;
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['id_unidad_fraccionamiento' => $exception->getMessage()]);
        }
    }

    /**
     * Cambio de aprobación que pide el formulario, o null si no corresponde.
     * Conserva las operaciones ya aprobadas y suma las que se habilitan ahora.
     *
     * @param  Collection<int, UnidadComercial>  $unidades
     */
    private function aprobacion(Producto $producto, UnidadComercial $actual, UnidadComercial $propuesta, Collection $unidades, mixed $envase): ?Closure
    {
        if (! is_string($envase) || $envase === '') {
            return null;
        }
        $base = $propuesta->es_unidad_base ? $propuesta : $unidades->first(static fn (UnidadComercial $unidad): bool => (bool) $unidad->es_unidad_base);
        $actualBase = $actual->es_unidad_base ? $actual : $base;
        $previa = $actualBase === null ? null : $this->politica->clasificacion($producto, $actual, $actualBase);
        $comercial = $propuesta->estado === UnidadComercial::ACTIVE_STATUS || $propuesta->habilitada_compra || $propuesta->habilitada_venta;
        if ($base === null || (! $comercial && $previa === null)) {
            return null;
        }
        $operaciones = array_values(array_unique([
            ...($previa['operaciones'] ?? []),
            ...($propuesta->habilitada_compra ? ['compra'] : []),
            ...($propuesta->habilitada_venta ? ['venta'] : []),
        ]));

        try {
            return app(PoliticaPresentacionAprobacionService::class)->cambioPresentacion($producto, $base, $propuesta, $envase, $operaciones);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['tipo_envase_primario' => $error->getMessage()]);
        }
    }

    private function almacen(): PoliticaPresentacionAlmacenService
    {
        return app(PoliticaPresentacionAlmacenService::class);
    }

    protected function bloquearProducto(string $connection, int|string $idProducto): Producto
    {
        return Producto::on($connection)->lockForUpdate()->findOrFail($idProducto);
    }

    /** @return Collection<int, UnidadComercial> */
    protected function bloquearUnidades(Producto $producto): Collection
    {
        return $producto->unidadesComerciales()->orderBy('id_unidad_comercial')->lockForUpdate()->get();
    }

    protected function persistir(UnidadComercial $unidad): void
    {
        if (! $unidad->save()) {
            throw ValidationException::withMessages(['guardar' => 'No se pudo guardar la presentación.']);
        }
        if ($unidad->wasRecentlyCreated && ! $unidad->es_unidad_base) {
            app(InventarioMatrizService::class)->asegurar($unidad->producto()->firstOrFail());
        }
    }

    /** @param Collection<int, UnidadComercial> $unidades */
    /** @param Collection<int, UnidadComercial> $unidades Presentaciones bloqueadas del mismo producto. */
    private function calcularPrecios(UnidadComercial $base, Collection $unidades): void
    {
        if (! $base->es_unidad_base || $base->precio_venta === null || $base->precio_venta === '0.0000') {
            throw ValidationException::withMessages(['precio_venta' => 'Introduce el precio de venta de una unidad base, mayor que cero.']);
        }
        $importes = app(ImporteCompraService::class);
        foreach ($unidades as $unidad) {
            if ($unidad->es_unidad_base) {
                continue;
            }
            try {
                $unidad->precio_venta = $importes->subtotal($unidad->factor_conversion_base, $base->precio_venta);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['precio_venta' => 'El precio calculado para '.$unidad->nombre.' supera el importe permitido.']);
            }
            if ($unidad->isDirty('precio_venta')) {
                $this->persistir($unidad);
            }
        }
    }

    private function validarDestinosActivos(Collection $unidades): void
    {
        foreach ($unidades as $unidad) {
            if ($unidad->estado !== UnidadComercial::ACTIVE_STATUS || $unidad->id_unidad_fraccionamiento === null) {
                continue;
            }
            $destino = $unidades->first(static fn (UnidadComercial $candidata): bool => (string) $candidata->getKey() === (string) $unidad->id_unidad_fraccionamiento);
            if ($destino?->estado !== UnidadComercial::ACTIVE_STATUS) {
                throw ValidationException::withMessages(['estado' => 'Una cadena activa no puede depender de una presentación inactiva.']);
            }
        }
    }

    private function validarPrecio(UnidadComercial $unidad): void
    {
        $precio = $unidad->getAttributes()['precio_venta'] ?? null;
        if ($precio !== null && ((! is_string($precio) && ! is_int($precio))
            || preg_match('/\A(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?\z/', (string) $precio) !== 1)) {
            throw ValidationException::withMessages(['precio_venta' => 'Introduce un precio no negativo con un máximo de cuatro decimales y catorce dígitos enteros.']);
        }
        if ($unidad->habilitada_venta && ($precio === null || preg_match('/[1-9]/', (string) $precio) !== 1)) {
            throw ValidationException::withMessages(['precio_venta' => 'Una presentación habilitada para venta necesita un precio positivo.']);
        }
    }
}
