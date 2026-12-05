<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\UnidadComercial;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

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

    /** @param array<string, mixed> $datos */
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
                    $this->historial->validarCambios($producto, $actual, $propuesta, $unidades);
                }
                $this->validarPrecio($propuesta);
                $instantanea = $unidades->filter(static fn (UnidadComercial $unidad): bool => $actual === null || (string) $unidad->getKey() !== (string) $actual->getKey())->push($propuesta);
                $this->conversiones->validarCadena($producto, $instantanea);
                $this->validarDestinosActivos($instantanea);
                $base = $instantanea->firstWhere('es_unidad_base', true);
                if ($actual !== null && $this->politica->clasificacion($producto, $actual, $base) !== null
                    && $this->politica->clasificacion($producto, $propuesta, $base) === null) {
                    throw ValidationException::withMessages(['politica' => 'El cambio requiere revisar y versionar la política aprobada de esta presentación.']);
                }
                $this->persistir($propuesta);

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
