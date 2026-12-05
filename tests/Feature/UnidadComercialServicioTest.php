<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use App\Services\PoliticaPresentacionService;
use App\Services\UnidadComercialAdministracionService;
use App\Services\UnidadComercialHistorialService;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class UnidadComercialServicioTest extends TestCase
{
    private MySqlConnection $connection;

    private int $profundidad = 0;

    private int $confirmadas = 0;

    private int $revertidas = 0;

    /** @var list<array<string, mixed>> */
    private array $guardadas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = Mockery::mock(MySqlConnection::class.'[transaction]', [
            static fn () => throw new LogicException('Este doble transaccional no permite abrir PDO.'),
            ':memory:', '', ['name' => 'sqlite', 'driver' => 'mysql'],
        ]);
        $this->connection->shouldReceive('transaction')->once()->andReturnUsing(function (Closure $callback): mixed {
            $this->profundidad++;
            try {
                $resultado = $callback($this->connection);
                $this->confirmadas++;

                return $resultado;
            } catch (Throwable $error) {
                $this->guardadas = [];
                $this->revertidas++;
                throw $error;
            } finally {
                $this->profundidad--;
            }
        });
        DB::purge('sqlite');
        DB::extend('sqlite', fn (): MySqlConnection => $this->connection);
    }

    public function test_new_presentation_is_always_inactive_non_base_and_unavailable(): void
    {
        $servicio = $this->servicio();
        $datos = $this->payload() + ['es_unidad_base' => 1, 'id_producto' => 999, 'estado' => 'ACTIVO', 'habilitada_compra' => 1, 'habilitada_venta' => 1];
        $resultado = $servicio->registrar('7', $datos);
        $this->assertSame('7', (string) $resultado->id_producto);
        $this->assertFalse($resultado->es_unidad_base);
        $this->assertSame('INACTIVO', $resultado->estado);
        $this->assertFalse($resultado->habilitada_compra);
        $this->assertFalse($resultado->habilitada_venta);
        $this->assertSame('1', $resultado->factor_conversion_base);
        $this->assertSame('1', (string) $resultado->id_unidad_fraccionamiento);
        $this->assertSame(1, $this->confirmadas);
        $this->assertCount(1, $this->guardadas);
        $this->assertArrayNotHasKey('producto_base_unico', $this->guardadas[0]);
    }

    public function test_unused_presentations_can_be_edited_without_changing_other_models(): void
    {
        $unidades = $this->unidades();
        $antes = $unidades->map(static fn (UnidadComercial $unidad): array => $unidad->getAttributes())->all();
        $datos = $this->payload() + ['estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0];
        $datos['factor_conversion_base'] = '20';
        $resultado = $this->servicio($unidades)->actualizar('7', '12', $datos);
        $this->assertSame('20', $resultado->factor_conversion_base);
        $this->assertSame($antes, $unidades->map(static fn (UnidadComercial $unidad): array => $unidad->getAttributes())->all());
        $this->assertCount(1, $this->guardadas);
    }

    public function test_full_unsigned_factor_is_preserved_as_text(): void
    {
        $datos = $this->payload();
        $datos['factor_conversion_base'] = '18446744073709551615';
        $resultado = $this->servicio()->registrar('7', $datos);
        $this->assertSame('18446744073709551615', $resultado->factor_conversion_base);
    }

    #[TestWith(['estado', 'ACTIVO'])]
    #[TestWith(['habilitada_compra', 1])]
    #[TestWith(['habilitada_venta', 1])]
    public function test_existing_inactive_unit_cannot_be_enabled_even_with_valid_mathematics(string $campo, mixed $valor): void
    {
        $datos = $this->payload() + ['estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0];
        $datos[$campo] = $valor;
        $servicio = $this->servicio();
        $this->rechazar(fn () => $servicio->actualizar('7', '12', $datos), 'estado');
    }

    public function test_missing_or_foreign_destination_is_rejected_before_saving(): void
    {
        $datos = $this->payload();
        $datos['id_unidad_fraccionamiento'] = 999;
        $servicio = $this->servicio();
        $this->rechazar(fn () => $servicio->registrar('7', $datos), 'id_unidad_fraccionamiento');
    }

    public function test_corrupt_base_snapshot_is_rejected_before_saving(): void
    {
        $unidades = $this->unidades()->reject(static fn (UnidadComercial $unidad): bool => $unidad->es_unidad_base);
        $servicio = $this->servicio($unidades);
        $this->rechazar(fn () => $servicio->registrar('7', $this->payload()), 'conversion');
    }

    public function test_history_blocks_a_factor_edit_before_persistence(): void
    {
        $historial = $this->historial([12 => ['utilizada' => true, 'existencias_positivas' => false]]);
        $servicio = $this->servicio(null, $historial);
        $datos = $this->payload() + ['estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0];
        $datos['factor_conversion_base'] = '20';
        $this->rechazar(fn () => $servicio->actualizar('7', '12', $datos), 'factor_conversion_base');
    }

    public function test_barcode_race_is_mapped_to_a_validation_error_without_retry(): void
    {
        $error = (new UniqueConstraintViolationException('sqlite', 'insert', [], new \PDOException('duplicate')))->setIndex('uq_uc_cod_barra');
        $servicio = $this->servicio(null, null, $error);
        $this->rechazar(fn () => $servicio->registrar('7', $this->payload()), 'cod_barra');
    }

    public function test_save_failure_propagates_and_does_not_retry(): void
    {
        $servicio = $this->servicio(null, null, new RuntimeException('Fallo simulado antes de persistir.'));
        try {
            $servicio->registrar('7', $this->payload());
            $this->fail('El error debe propagarse.');
        } catch (RuntimeException $error) {
            $this->assertSame('Fallo simulado antes de persistir.', $error->getMessage());
        }
        $this->assertSame(0, $this->confirmadas);
        $this->assertSame(1, $this->revertidas);
        $this->assertSame([], $this->guardadas);
        $this->assertSame(0, $this->profundidad);
    }

    public function test_unit_from_another_product_is_not_found_in_the_locked_snapshot(): void
    {
        $servicio = $this->servicio();
        $this->expectException(ModelNotFoundException::class);
        $servicio->actualizar('7', '999', $this->payload());
    }

    public function test_positive_stock_prevents_deactivation(): void
    {
        $unidades = $this->unidades();
        $unidades->last()->estado = 'ACTIVO';
        $servicio = $this->servicio($unidades, $this->historial([12 => ['utilizada' => true, 'existencias_positivas' => true]]));
        $datos = $this->payload() + ['estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0];
        $datos['factor_conversion_base'] = '10';
        $this->rechazar(fn () => $servicio->actualizar('7', '12', $datos), 'estado');
    }

    public function test_an_active_chain_cannot_be_redirected_to_an_inactive_unit(): void
    {
        $unidades = $this->unidades();
        $unidades->push($this->unidad(['id_unidad_comercial' => 13, 'estado' => 'ACTIVO', 'factor_conversion_base' => '100']));
        $servicio = $this->servicio($unidades);
        $datos = $this->payload() + ['estado' => 'ACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0];
        $datos['factor_conversion_base'] = '100';
        $datos['id_unidad_fraccionamiento'] = '12';
        $this->rechazar(fn () => $servicio->actualizar('7', '13', $datos), 'estado');
    }

    private function rechazar(Closure $operacion, string $campo): void
    {
        try {
            $operacion();
            $this->fail('La operación debía rechazarse.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($campo, $error->errors());
        }
        $this->assertSame([], $this->guardadas);
        $this->assertSame(0, $this->confirmadas);
        $this->assertSame(1, $this->revertidas);
    }

    /** @param Collection<int, UnidadComercial>|null $unidades */
    private function servicio(?Collection $unidades = null, ?UnidadComercialHistorialService $historial = null, ?Throwable $fallo = null): UnidadComercialAdministracionService
    {
        $producto = (new Producto)->newFromBuilder(['id_producto' => 7, 'estado' => 'ACTIVO']);
        $producto->setConnection('sqlite');
        $unidades ??= $this->unidades();
        $servicio = Mockery::mock(UnidadComercialAdministracionService::class.'[bloquearProducto,bloquearUnidades,persistir]', [
            new ConversionPresentacionService, $historial ?? $this->historial(), $this->app->make(PoliticaPresentacionService::class),
        ])->shouldAllowMockingProtectedMethods();
        $servicio->shouldReceive('bloquearProducto')->once()->with('sqlite', '7')->andReturnUsing(function () use ($producto): Producto {
            $this->assertSame(1, $this->profundidad);

            return $producto;
        });
        $servicio->shouldReceive('bloquearUnidades')->once()->with($producto)->andReturnUsing(function () use ($unidades): Collection {
            $this->assertSame(1, $this->profundidad);

            return $unidades;
        });
        $servicio->shouldReceive('persistir')->atMost()->once()->andReturnUsing(function (UnidadComercial $unidad) use ($fallo): void {
            $this->assertSame(1, $this->profundidad);
            if ($fallo !== null) {
                throw $fallo;
            }
            $this->guardadas[] = $unidad->getAttributes();
        });

        return $servicio;
    }

    /** @param array<int, array{utilizada: bool, existencias_positivas: bool}> $datos */
    private function historial(array $datos = []): UnidadComercialHistorialService
    {
        $historial = Mockery::mock(UnidadComercialHistorialService::class.'[resumen]');
        $historial->shouldReceive('resumen')->andReturnUsing(static fn (UnidadComercial $unidad): array => $datos[$unidad->getKey()] ?? ['utilizada' => false, 'existencias_positivas' => false]);

        return $historial;
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['nombre' => 'Caja de una unidad', 'sigla' => 'CJ', 'descripcion' => null, 'cod_barra' => '000123',
            'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => '1', 'precio_venta' => null];
    }

    /** @return Collection<int, UnidadComercial> */
    private function unidades(): Collection
    {
        return new Collection([
            $this->unidad(['id_unidad_comercial' => 1, 'es_unidad_base' => 1, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null, 'estado' => 'ACTIVO']),
            $this->unidad(),
        ]);
    }

    /** @param array<string, mixed> $cambios */
    private function unidad(array $cambios = []): UnidadComercial
    {
        return (new UnidadComercial)->newFromBuilder(array_replace([
            'id_unidad_comercial' => 12, 'id_producto' => 7, 'es_unidad_base' => 0, 'factor_conversion_base' => '10',
            'id_unidad_fraccionamiento' => 1, 'estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0,
            'precio_venta' => null, 'cod_barra' => null,
        ], $cambios));
    }
}
