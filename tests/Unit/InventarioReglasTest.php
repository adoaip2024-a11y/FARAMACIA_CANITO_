<?php

namespace Tests\Unit;

use App\Models\ExistenciaPresentacion;
use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use App\Services\InventarioMatrizService;
use App\Services\InventarioMovimientoService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InventarioReglasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (): MySqlConnection => new MySqlConnection(static fn () => throw new LogicException('PDO prohibido en las reglas offline.'), ':memory:', '', ['name' => 'sqlite']));
    }

    public function test_physical_boxes_blisters_and_units_equal_287_without_repackaging(): void
    {
        $unidades = [];
        $existencias = [];
        foreach ([[1, '100', '2'], [2, '10', '8'], [3, '1', '7']] as [$id, $factor, $cantidad]) {
            $unidades[] = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => $id, 'id_producto' => 7, 'factor_conversion_base' => $factor]);
            $existencias[] = (new ExistenciaPresentacion)->newFromBuilder(['id_unidad_comercial' => $id, 'id_producto' => 7, 'cantidad' => $cantidad]);
        }
        $this->assertSame('287', app(InventarioMatrizService::class)->saldoFisico($existencias, $unidades));
        $this->assertSame('2', $existencias[0]->cantidad);
    }

    public function test_matrix_refuses_to_write_outside_a_transaction_before_opening_pdo(): void
    {
        $this->expectException(LogicException::class);
        app(InventarioMatrizService::class)->asegurar((new Producto)->newFromBuilder(['id_producto' => 7]));
    }

    public function test_matrix_rejects_a_unit_from_a_different_product(): void
    {
        $unidad = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 1, 'id_producto' => 8, 'factor_conversion_base' => '1']);
        $existencia = (new ExistenciaPresentacion)->newFromBuilder(['id_unidad_comercial' => 1, 'id_producto' => 7, 'cantidad' => '0']);
        $this->expectException(ValidationException::class);
        app(InventarioMatrizService::class)->saldoFisico([$existencia], [$unidad]);
    }

    public function test_stock_addition_and_subtraction_preserve_unsigned_precision(): void
    {
        $c = app(ConversionPresentacionService::class);
        $this->assertSame('18446744073709551615', $c->sumar('9223372036854775808', '9223372036854775807'));
        $this->assertSame('9223372036854775808', $c->restar('18446744073709551615', '9223372036854775807'));
        $this->assertSame('0', $c->restar('5', '5'));
    }

    #[TestWith(['sumar', '18446744073709551615', '1'])]
    #[TestWith(['restar', '2', '3'])]
    public function test_overflow_and_negative_stock_are_rejected(string $method, string $saldo, string $cantidad): void
    {
        $this->expectException(ValidationException::class);
        app(ConversionPresentacionService::class)->{$method}($saldo, $cantidad);
    }

    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['1.5'])]
    #[TestWith(['9223372036854775808'])]
    #[TestWith([1.0])]
    public function test_movement_inputs_are_positive_and_fit_signed_bigint(mixed $cantidad): void
    {
        $this->expectException(ValidationException::class);
        app(ConversionPresentacionService::class)->cantidadMovimiento($cantidad);
    }

    public function test_maximum_signed_movement_is_accepted_without_float(): void
    {
        $this->assertSame('9223372036854775807', app(ConversionPresentacionService::class)->cantidadMovimiento('9223372036854775807'));
    }

    public function test_duplicate_pairs_and_empty_documents_are_rejected_without_sql(): void
    {
        $fila = ['id_lote' => '1', 'id_unidad_comercial' => '2', 'cantidad' => '3'];
        foreach ([[], [$fila, $fila]] as $filas) {
            try {
                app(InventarioMovimientoService::class)->normalizar($filas);
                $this->fail('No puede admitirse un documento vacío o duplicado.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('cantidad', $error->errors());
            }
        }
    }

    public function test_normalization_is_stable_for_idempotent_comparison(): void
    {
        $a = ['id_lote' => 1, 'id_unidad_comercial' => 2, 'cantidad' => 3];
        $b = ['id_lote' => 2, 'id_unidad_comercial' => 1, 'cantidad' => 4];
        $s = app(InventarioMovimientoService::class);
        $this->assertSame($s->normalizar([$a, $b]), $s->normalizar([$b, $a]));
        $this->assertSame('3', $s->normalizar([$a])[0]['cantidad']);
    }

    public function test_movement_rows_are_text_even_when_mariadb_returns_native_integers(): void
    {
        $connection = Mockery::mock(MySqlConnection::class.'[select]', [
            static fn () => throw new LogicException('PDO prohibido en las reglas offline.'), ':memory:', '', ['name' => 'sqlite'],
        ]);
        $connection->shouldReceive('select')->andReturn([
            (object) ['id_producto' => 7, 'id_lote' => 31, 'id_unidad_comercial' => 2, 'cantidad' => 10],
            (object) ['id_producto' => 7, 'id_lote' => 32, 'id_unidad_comercial' => 2, 'cantidad' => 4],
        ]);
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (): MySqlConnection => $connection);
        $s = app(InventarioMovimientoService::class);
        $movimiento = (object) ['id_movimiento_presentacion' => 90];

        $this->assertEquals([
            (object) ['id_producto' => '7', 'id_lote' => '31', 'id_unidad_comercial' => '2', 'cantidad' => '10'],
            (object) ['id_producto' => '7', 'id_lote' => '32', 'id_unidad_comercial' => '2', 'cantidad' => '4'],
        ], $s->filas($movimiento));
        $this->assertSame('10', $s->filas($movimiento)[0]->cantidad);
        $producto = (new Producto)->newFromBuilder(['id_producto' => 7]);
        $this->assertTrue($s->coincideFilas($movimiento, $producto, [
            ['id_lote' => '31', 'id_unidad_comercial' => '2', 'cantidad' => '10'],
            ['id_lote' => '32', 'id_unidad_comercial' => '2', 'cantidad' => '4'],
        ], false));
    }
}
