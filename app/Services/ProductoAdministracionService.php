<?php

namespace App\Services;

use App\Models\Categoria;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Umedida;
use App\Models\UnidadComercial;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ProductoAdministracionService
{
    private const ATRIBUTOS_PRODUCTO = ['nombre', 'concentracion', 'contenido', 'descripcion', 'estado', 'stock_minimo', 'requiere_vencimiento', 'id_categoria', 'id_forma_farmaceutica', 'id_medida'];

    public function __construct(private readonly ProductoHistorialService $historial) {}

    /** @param array<string, mixed> $datos Datos validados por GuardarProductoRequest. */
    public function registrar(array $datos): Producto
    {
        $producto = new Producto;
        $connection = $producto->getConnection();
        $producto->setConnection($connection->getName());

        try {
            return $connection->transaction(function () use ($producto, $datos): Producto {
                $this->validarCatalogos($producto, $datos);
                $producto->fill(Arr::only($datos, self::ATRIBUTOS_PRODUCTO));
                if (! $producto->save()) {
                    throw ValidationException::withMessages(['guardar' => 'No se pudo registrar el producto.']);
                }

                $base = new UnidadComercial;
                $base->setConnection($producto->getConnectionName());
                $base->fill(Arr::only($datos['base'], ['nombre', 'sigla', 'descripcion', 'cod_barra']));
                $base->producto()->associate($producto);
                $base->estado = UnidadComercial::ACTIVE_STATUS;
                $base->es_unidad_base = true;
                $base->factor_conversion_base = '1';
                $base->id_unidad_fraccionamiento = null;
                $base->habilitada_compra = false;
                $base->habilitada_venta = false;
                $base->precio_venta = null;
                if (! $base->save()) {
                    throw ValidationException::withMessages(['guardar' => 'No se pudo registrar la unidad base.']);
                }

                $this->registrarEmpaqueInicial($producto, $base, $datos['empaque'] ?? []);
                $producto->setRelation('unidadBase', $base);

                return $producto;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index === 'uq_uc_cod_barra') {
                throw ValidationException::withMessages(['base.cod_barra' => 'Este código de barras ya pertenece a una presentación comercial.']);
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $datos Datos validados por GuardarProductoRequest. */
    public function actualizar(int|string $idProducto, array $datos): Producto
    {
        $model = new Producto;
        $connection = $model->getConnection();
        $connectionName = $connection->getName();

        return $connection->transaction(function () use ($idProducto, $datos, $connectionName): Producto {
            $producto = Producto::on($connectionName)->lockForUpdate()->findOrFail($idProducto);
            $base = $producto->unidadesComerciales()->where('es_unidad_base', true)->lockForUpdate()->get();
            if ($base->count() !== 1 || (string) $base->first()->factor_conversion_base !== '1'
                || $base->first()->id_unidad_fraccionamiento !== null) {
                throw ValidationException::withMessages(['estado' => 'El producto debe conservar exactamente una unidad base válida. Revisa su configuración antes de guardar.']);
            }
            if ($datos['estado'] === Producto::ACTIVE_STATUS && $base->first()->estado !== UnidadComercial::ACTIVE_STATUS) {
                throw ValidationException::withMessages(['estado' => 'No se puede activar el producto mientras su unidad base esté inactiva.']);
            }

            $this->historial->validarIdentidad($producto, $datos, $this->historial->tieneHistorial($producto));
            $this->validarCatalogos($producto, $datos);
            $producto->fill(Arr::only($datos, self::ATRIBUTOS_PRODUCTO));
            if (! $producto->save()) {
                throw ValidationException::withMessages(['guardar' => 'No se pudo actualizar el producto.']);
            }

            return $producto;
        });
    }

    /** @param array{tipo?: ?string, unidades_por_caja?: ?string, blisteres_por_caja?: ?string, unidades_por_blister?: ?string} $empaque */
    private function registrarEmpaqueInicial(Producto $producto, UnidadComercial $base, array $empaque): void
    {
        $tipo = $empaque['tipo'] ?? null;
        if ($tipo === null) {
            return;
        }

        $conversion = app(ConversionPresentacionService::class);
        $presentaciones = app(UnidadComercialAdministracionService::class);
        $destino = $base;

        if ($tipo === 'caja_blister') {
            $porBlister = $conversion->entero($empaque['unidades_por_blister'], 'empaque.unidades_por_blister');
            $blisteres = $conversion->entero($empaque['blisteres_por_caja'], 'empaque.blisteres_por_caja');
            try {
                $porCaja = $conversion->cantidadBase($blisteres, $porBlister);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['empaque.blisteres_por_caja' => 'El total de unidades por caja supera el máximo admitido.']);
            }

            $destino = $presentaciones->registrar($producto->getKey(), [
                'nombre' => 'Blíster x '.$porBlister,
                'sigla' => 'BL',
                'factor_conversion_base' => $porBlister,
                'id_unidad_fraccionamiento' => $base->getKey(),
            ]);
        } else {
            $porCaja = $conversion->entero($empaque['unidades_por_caja'], 'empaque.unidades_por_caja');
        }

        $presentaciones->registrar($producto->getKey(), [
            'nombre' => 'Caja x '.$porCaja,
            'sigla' => 'CJ',
            'factor_conversion_base' => $porCaja,
            'id_unidad_fraccionamiento' => $destino->getKey(),
        ]);
    }

    /** @param array<string, mixed> $datos */
    private function validarCatalogos(Producto $producto, array $datos): void
    {
        $connection = $producto->getConnectionName();
        $categoria = Categoria::on($connection)->lockForUpdate()->find($datos['id_categoria']);
        if ($categoria === null) {
            throw ValidationException::withMessages(['id_categoria' => 'La categoría seleccionada no existe.']);
        }
        if ($categoria->estado !== Categoria::ACTIVE_STATUS
            && (! $producto->exists || (string) $producto->id_categoria !== (string) $categoria->getKey())) {
            throw ValidationException::withMessages(['id_categoria' => 'Selecciona una categoría activa. Solo puedes conservar una categoría inactiva ya asociada.']);
        }
        foreach (['id_forma_farmaceutica' => FormaFarmaceutica::class, 'id_medida' => Umedida::class] as $field => $class) {
            if ($class::on($connection)->lockForUpdate()->find($datos[$field]) === null) {
                throw ValidationException::withMessages([$field => 'La opción seleccionada ya no existe.']);
            }
        }
    }
}
