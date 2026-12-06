<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use App\Services\PoliticaPresentacionService;
use App\Services\UnidadComercialAdministracionService;
use App\Services\UnidadComercialHistorialService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UnidadComercialHistorialTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (array $config, string $name): MySqlConnection => new class(static fn () => throw new LogicException('No se permite ejecutar SQL en las pruebas de historial.'), ':memory:', '', ['name' => $name, 'driver' => 'mysql']) extends MySqlConnection
        {
            protected function escapeString(mixed $value): string
            {
                return "'".str_replace("'", "''", $value)."'";
            }
        });
    }

    public function test_history_compiles_selects_for_all_document_types_and_zero_balance_movements(): void
    {
        $resumen = null;
        $log = DB::connection()->pretend(function () use (&$resumen): void {
            $resumen = (new UnidadComercialHistorialService)->resumen($this->unidad());
        });
        $this->assertSame(['utilizada' => false, 'existencias_positivas' => false], $resumen);
        $this->assertCount(6, $log);
        foreach ($log as $consulta) {
            $this->assertStringStartsWith('select ', $consulta['query']);
            $this->assertContains(12, $consulta['bindings']);
            $this->assertStringNotContainsString('estado', $consulta['query']);
        }
        foreach (['detalle_compra', 'detalle_venta', 'detalle_ingreso', 'detalle_egreso'] as $i => $tabla) {
            $this->assertStringContainsString($tabla, $log[$i + 1]['query']);
        }
        $this->assertStringContainsString('detalle_movimiento_presentacion', $log[5]['query']);
        $this->assertStringNotContainsString('cantidad', $log[5]['query']);
    }

    public function test_mysql_lock_queries_cover_product_and_ordered_presentations_without_opening_pdo(): void
    {
        $servicio = new UnidadComercialAdministracionService(new ConversionPresentacionService, new UnidadComercialHistorialService, $this->app->make(PoliticaPresentacionService::class));
        $log = DB::connection()->pretend(function () use ($servicio): void {
            try {
                (new \ReflectionMethod(UnidadComercialAdministracionService::class, 'bloquearProducto'))->invoke($servicio, 'sqlite', 7);
            } catch (ModelNotFoundException) {
            }
            (new \ReflectionMethod(UnidadComercialAdministracionService::class, 'bloquearUnidades'))->invoke($servicio, $this->producto());
        });
        $this->assertCount(2, $log);
        $this->assertStringContainsString('producto', $log[0]['query']);
        $this->assertStringContainsString('unidad_comercial', $log[1]['query']);
        $this->assertStringContainsString('order by', $log[1]['query']);
        foreach ($log as $consulta) {
            $this->assertStringContainsString('for update', $consulta['query']);
        }
    }

    #[TestWith(['factor_conversion_base', '20'])]
    #[TestWith(['id_unidad_fraccionamiento', 99])]
    public function test_used_factor_and_destination_cannot_be_reinterpreted(string $campo, mixed $valor): void
    {
        $actual = $this->unidad();
        $propuesta = clone $actual;
        $propuesta->{$campo} = $valor;
        $historial = $this->historial([12 => ['utilizada' => true, 'existencias_positivas' => false]]);
        $this->expectException(ValidationException::class);
        $historial->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
    }

    public function test_unused_destination_is_also_protected_when_its_container_has_history(): void
    {
        $actual = $this->unidad();
        $caja = $this->unidad(['id_unidad_comercial' => 13, 'factor_conversion_base' => '100', 'id_unidad_fraccionamiento' => 12]);
        $propuesta = clone $actual;
        $propuesta->factor_conversion_base = '20';
        $historial = $this->historial([13 => ['utilizada' => true, 'existencias_positivas' => false]]);
        $this->expectException(ValidationException::class);
        $historial->validarCambios($this->producto(), $actual, $propuesta, [$actual, $caja]);
    }

    public function test_positive_stock_protects_structure_even_without_document_history(): void
    {
        $actual = $this->unidad();
        $propuesta = clone $actual;
        $propuesta->factor_conversion_base = '20';
        $historial = $this->historial([12 => ['utilizada' => false, 'existencias_positivas' => true]]);
        $this->expectException(ValidationException::class);
        $historial->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
    }

    public function test_unused_factor_can_be_corrected_without_mutating_the_original_snapshot(): void
    {
        $actual = $this->unidad();
        $antes = $actual->getAttributes();
        $propuesta = clone $actual;
        $propuesta->factor_conversion_base = '20';
        $this->historial()->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
        $this->assertSame($antes, $actual->getAttributes());
    }

    public function test_descriptive_edits_preserve_historical_conversion(): void
    {
        $actual = $this->unidad();
        $propuesta = clone $actual;
        $propuesta->nombre = 'Texto corregido';
        $historial = $this->historial();
        $historial->shouldNotReceive('resumen');
        $historial->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
        $this->assertSame('10', $actual->factor_conversion_base);
    }

    #[TestWith(['estado', 'ACTIVO'])]
    #[TestWith(['habilitada_compra', true])]
    #[TestWith(['habilitada_venta', true])]
    public function test_no_activation_or_new_commercial_permission_is_available(string $campo, mixed $valor): void
    {
        $actual = $this->unidad();
        $propuesta = clone $actual;
        $propuesta->{$campo} = $valor;
        $this->expectException(ValidationException::class);
        $this->historial()->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
    }

    public function test_the_error_points_to_what_must_change_before_activating(): void
    {
        $actual = $this->unidad();
        $propuesta = clone $actual;
        $propuesta->estado = 'ACTIVO';
        $inactivo = $this->producto();
        $inactivo->estado = 'INACTIVO';
        foreach ([[$inactivo, 'estado'], [$this->producto(), 'tipo_envase_primario']] as [$producto, $campo]) {
            try {
                $this->historial()->validarCambios($producto, $actual, $propuesta, [$actual]);
                $this->fail('La activación debía rechazarse.');
            } catch (ValidationException $error) {
                $this->assertSame([$campo], array_keys($error->errors()));
            }
        }
    }

    public function test_active_product_base_cannot_be_deactivated(): void
    {
        $actual = $this->unidad(['es_unidad_base' => 1, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null, 'estado' => 'ACTIVO']);
        $propuesta = clone $actual;
        $propuesta->estado = 'INACTIVO';
        $this->expectException(ValidationException::class);
        $this->historial()->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
    }

    public function test_positive_stock_blocks_deactivation(): void
    {
        $actual = $this->unidad(['estado' => 'ACTIVO']);
        $propuesta = clone $actual;
        $propuesta->estado = 'INACTIVO';
        $historial = $this->historial([12 => ['utilizada' => true, 'existencias_positivas' => true]]);
        $this->expectException(ValidationException::class);
        $historial->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
    }

    #[TestWith(['id_producto', 999])]
    #[TestWith(['id_unidad_comercial', 999])]
    #[TestWith(['es_unidad_base', true])]
    public function test_owner_and_base_identity_are_immutable(string $campo, mixed $valor): void
    {
        $actual = $this->unidad();
        $propuesta = clone $actual;
        $propuesta->{$campo} = $valor;
        $this->expectException(ValidationException::class);
        $this->historial()->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
    }

    public function test_disabling_a_commercial_permission_does_not_deactivate_the_unit(): void
    {
        $actual = $this->unidad(['estado' => 'ACTIVO', 'habilitada_venta' => 1]);
        $propuesta = clone $actual;
        $propuesta->habilitada_venta = false;
        $this->historial()->validarCambios($this->producto(), $actual, $propuesta, [$actual]);
        $this->assertSame('ACTIVO', $propuesta->estado);
        $this->assertFalse($propuesta->habilitada_venta);
    }

    /** @param array<int, array{utilizada: bool, existencias_positivas: bool}> $resumenes */
    private function historial(array $resumenes = []): UnidadComercialHistorialService
    {
        $historial = Mockery::mock(UnidadComercialHistorialService::class.'[resumen]');
        $historial->shouldReceive('resumen')->andReturnUsing(static fn (UnidadComercial $unidad): array => $resumenes[$unidad->getKey()]
            ?? ['utilizada' => false, 'existencias_positivas' => false]);

        return $historial;
    }

    private function producto(): Producto
    {
        return (new Producto)->newFromBuilder(['id_producto' => 7, 'estado' => 'ACTIVO']);
    }

    /** @param array<string, mixed> $cambios */
    private function unidad(array $cambios = []): UnidadComercial
    {
        return (new UnidadComercial)->newFromBuilder(array_replace([
            'id_unidad_comercial' => 12, 'id_producto' => 7, 'factor_conversion_base' => '10',
            'id_unidad_fraccionamiento' => 1, 'es_unidad_base' => 0, 'estado' => 'INACTIVO',
            'habilitada_compra' => 0, 'habilitada_venta' => 0,
        ], $cambios));
    }
}
