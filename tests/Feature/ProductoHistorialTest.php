<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Services\CatalogoAuxiliarService;
use App\Services\ProductoHistorialService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ProductoHistorialTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (array $config, string $name): MySqlConnection => new class(static fn () => throw new LogicException('No se permiten conexiones SQL en estas pruebas de historial.'), ':memory:', '', ['driver' => 'mysql', 'name' => $name]) extends MySqlConnection
        {
            /** Format pretend logs only; this text is never executed. */
            protected function escapeString(mixed $value): string
            {
                return "'".str_replace("'", "''", $value)."'";
            }
        });
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function cambiosDeIdentidad(): iterable
    {
        yield 'concentracion' => ['concentracion', '1000 mg'];
        yield 'contenido' => ['contenido', '120 mL'];
        yield 'forma' => ['id_forma_farmaceutica', 99];
        yield 'medida' => ['id_medida', 99];
        yield 'vencimiento' => ['requiere_vencimiento', '0'];
    }

    #[DataProvider('cambiosDeIdentidad')]
    public function test_historical_identity_changes_are_rejected_without_modifying_the_model(string $field, mixed $value): void
    {
        $producto = $this->producto();
        $before = $producto->getAttributes();
        try {
            (new ProductoHistorialService)->validarIdentidad($producto, [$field => $value], true);
            $this->fail('El cambio histórico debió ser rechazado.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field => ['Este atributo está protegido porque el producto tiene lotes o historial operativo.']], $exception->errors());
        }
        $this->assertSame($before, $producto->getAttributes());
    }

    public function test_descriptive_changes_and_unchanged_relations_do_not_reinterpret_history(): void
    {
        $producto = $this->producto();
        (new ProductoHistorialService)->validarIdentidad($producto, [
            'nombre' => 'Nombre corregido', 'descripcion' => 'Corrección descriptiva', 'id_categoria' => 8,
            'stock_minimo' => '35', 'estado' => 'INACTIVO', 'concentracion' => '500 mg', 'contenido' => '100 tabletas',
            'id_forma_farmaceutica' => '4', 'id_medida' => '5', 'requiere_vencimiento' => '1',
        ], true);
        $this->assertSame([], $producto->getDirty());
    }

    #[TestWith([0])]
    #[TestWith(['0'])]
    #[TestWith([false])]
    public function test_unchanged_false_expiry_flag_does_not_produce_a_false_history_conflict(mixed $flag): void
    {
        $producto = $this->producto();
        $producto->setRawAttributes(array_replace($producto->getAttributes(), ['requiere_vencimiento' => 0]), true);
        (new ProductoHistorialService)->validarIdentidad($producto, ['requiere_vencimiento' => $flag], true);
        $this->assertFalse($producto->requiere_vencimiento);
    }

    public function test_identity_can_be_corrected_before_any_lot_or_operation_exists(): void
    {
        $producto = $this->producto();
        (new ProductoHistorialService)->validarIdentidad($producto, ['concentracion' => '250 mg'], false);
        $this->assertSame('500 mg', $producto->concentracion);
    }

    public function test_history_compiles_selects_for_all_document_types_and_zero_balance_movements(): void
    {
        $result = null;
        $log = DB::connection()->pretend(function () use (&$result): void {
            $result = (new ProductoHistorialService)->tieneHistorial($this->producto());
        });
        $this->assertFalse($result);
        $this->assertCount(6, $log);
        foreach ($log as $query) {
            $this->assertStringStartsWith('select ', $query['query']);
            $this->assertContains(7, $query['bindings']);
            $this->assertStringNotContainsString('`estado`', $query['query']);
        }
        foreach (['detalle_compra', 'detalle_venta', 'detalle_ingreso', 'detalle_egreso'] as $index => $table) {
            $this->assertStringContainsString('from `'.$table.'`', $log[$index + 1]['query']);
            $this->assertStringContainsString('in (select `id_unidad_comercial` from `unidad_comercial`', $log[$index + 1]['query']);
        }
        $this->assertStringContainsString('`cantidad` > 0 or exists', $log[5]['query']);
        $this->assertStringContainsString('from `detalle_movimiento_presentacion`', $log[5]['query']);
    }

    public function test_form_catalogs_keep_the_current_category_without_offering_other_inactive_categories(): void
    {
        $log = DB::connection()->pretend(fn () => (new CatalogoAuxiliarService)->formularioProductos($this->producto()));
        $this->assertCount(3, $log);
        $this->assertStringContainsString("where (`estado` = 'ACTIVO' or `id_categoria` = 3)", $log[0]['query']);
        $this->assertSame(['ACTIVO', 3], $log[0]['bindings']);
        $this->assertStringContainsString('from `forma_farmaceutica`', $log[1]['query']);
        $this->assertStringContainsString('from `umedida`', $log[2]['query']);
    }

    private function producto(): Producto
    {
        return (new Producto)->newFromBuilder([
            'id_producto' => 7, 'id_categoria' => 3, 'concentracion' => '500 mg', 'contenido' => '100 tabletas',
            'id_forma_farmaceutica' => 4, 'id_medida' => 5, 'requiere_vencimiento' => 1,
        ]);
    }
}
