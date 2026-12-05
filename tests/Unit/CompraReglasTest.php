<?php

namespace Tests\Unit;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\UnidadComercial;
use App\Services\CompraConsultaService;
use App\Services\CompraRecepcionService;
use App\Services\ImporteCompraService;
use App\Services\LoteRegistroService;
use App\Services\PoliticaPresentacionService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CompraReglasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (): MySqlConnection => new MySqlConnection(static fn () => throw new LogicException('PDO prohibido en las reglas offline.'), ':memory:', '', ['name' => $name]));
        }
    }

    #[TestWith(['3', '10.1234', '30.3702'])]
    #[TestWith(['2', '5.5', '11.0000'])]
    #[TestWith(['18446744073709551615', '0', '0.0000'])]
    #[TestWith(['1', '99999999999999.9999', '99999999999999.9999'])]
    public function test_exact_decimal_subtotals_without_float(string $quantity, string $cost, string $expected): void
    {
        $this->assertSame($expected, app(ImporteCompraService::class)->subtotal($quantity, $cost));
    }

    public function test_total_preserves_four_decimals_and_financial_equality(): void
    {
        $this->assertSame('41.3702', app(ImporteCompraService::class)->total(['30.3702', '11.0000']));
        $compra = (new Compra)->newFromBuilder(['monto_total' => '41.3702']);
        $detalles = [(new DetalleCompra)->newFromBuilder(['cantidad' => '3', 'costo_unitario' => '10.1234', 'subtotal' => '30.3702']),
            (new DetalleCompra)->newFromBuilder(['cantidad' => '2', 'costo_unitario' => '5.5000', 'subtotal' => '11.0000'])];
        app(CompraRecepcionService::class)->cuadrar($compra, $detalles);
        $this->assertTrue(true);
    }

    #[TestWith(['-1'])]
    #[TestWith(['1e2'])]
    #[TestWith(['1,50'])]
    #[TestWith(['1.00001'])]
    #[TestWith(['01'])]
    #[TestWith(['100000000000000'])]
    #[TestWith([1.5])]
    public function test_invalid_prices_are_rejected(mixed $cost): void
    {
        $this->expectException(ValidationException::class);
        app(ImporteCompraService::class)->importe($cost);
    }

    #[TestWith(['subtotal'])]
    #[TestWith(['total'])]
    public function test_money_overflow_is_rejected(string $operation): void
    {
        $this->expectException(ValidationException::class);
        $money = app(ImporteCompraService::class);
        if ($operation === 'total') {
            $money->total(['99999999999999.9999', '0.0001']);
        } else {
            $money->subtotal('2', '99999999999999.9999');
        }
    }

    #[TestWith(['subtotal'])]
    #[TestWith(['total'])]
    #[TestWith(['empty'])]
    public function test_incorrect_financial_document_is_rejected(string $problem): void
    {
        $compra = (new Compra)->newFromBuilder(['monto_total' => $problem === 'total' ? '99.0000' : '20.0000']);
        $detalles = $problem === 'empty' ? [] : [(new DetalleCompra)->newFromBuilder(['cantidad' => '2', 'costo_unitario' => '10.0000', 'subtotal' => $problem === 'subtotal' ? '19.0000' : '20.0000'])];
        $this->expectException(ValidationException::class);
        app(CompraRecepcionService::class)->cuadrar($compra, $detalles);
    }

    public function test_receipt_metadata_is_canonical_and_order_independent(): void
    {
        $service = app(CompraRecepcionService::class);
        $a = ['id_detalle_compra' => '12', 'lotes' => [$this->lot('B'), $this->lot('A')]];
        $b = ['id_detalle_compra' => '2', 'lotes' => [$this->lot('C')]];
        $expected = $service->normalizar([$a, $b]);
        $a['lotes'] = array_reverse($a['lotes']);
        $this->assertSame($expected, $service->normalizar([$b, $a]));
        $this->assertSame([2, 12], array_keys($expected));
    }

    #[TestWith(['empty'])]
    #[TestWith(['detail'])]
    #[TestWith(['lot'])]
    #[TestWith(['zero'])]
    #[TestWith(['overflow'])]
    #[TestWith(['date'])]
    public function test_invalid_receipt_rows_fail_before_sql(string $problem): void
    {
        $row = ['id_detalle_compra' => '1', 'lotes' => [$this->lot('A')]];
        $rows = [$row];
        if ($problem === 'empty') {
            $rows = [];
        }
        if ($problem === 'detail') {
            $rows[] = $row;
        }
        if ($problem === 'lot') {
            $rows[0]['lotes'][] = $this->lot('A');
        }
        if ($problem === 'zero') {
            $rows[0]['lotes'][0]['cantidad'] = '0';
        }
        if ($problem === 'overflow') {
            $rows[0]['lotes'][0]['cantidad'] = '9223372036854775808';
        }
        if ($problem === 'date') {
            $rows[0]['lotes'][0]['fecha_vencimiento'] = '2027-02-30';
        }
        $this->expectException(ValidationException::class);
        app(CompraRecepcionService::class)->normalizar($rows);
    }

    public function test_lot_creation_requires_the_document_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(LoteRegistroService::class)->crearPendiente((new Producto)->newFromBuilder(['id_producto' => 1]), [], '10');
    }

    public function test_models_use_existing_tables_and_relationship_columns(): void
    {
        $this->assertSame(['proveedor', 'id_proveedor', false], [(new Proveedor)->getTable(), (new Proveedor)->getKeyName(), (new Proveedor)->timestamps]);
        $this->assertSame(['compra', 'id_compra', false], [(new Compra)->getTable(), (new Compra)->getKeyName(), (new Compra)->timestamps]);
        $this->assertSame(['detalle_compra', 'id_detalle_compra', false], [(new DetalleCompra)->getTable(), (new DetalleCompra)->getKeyName(), (new DetalleCompra)->timestamps]);
        $this->assertSame('compra.id_proveedor', (new Proveedor)->compras()->getQualifiedForeignKeyName());
        $this->assertSame('id_proveedor', (new Compra)->proveedor()->getForeignKeyName());
        $this->assertSame('id_usuario', (new Compra)->usuario()->getForeignKeyName());
        $this->assertSame('detalle_compra.id_compra', (new Compra)->detalles()->getQualifiedForeignKeyName());
        $this->assertSame('id_unidad_comercial', (new DetalleCompra)->unidadComercial()->getForeignKeyName());
        $this->assertSame('id_compra', (new DetalleCompra)->compra()->getForeignKeyName());
        $this->assertSame('lote.id_detalle_compra', (new DetalleCompra)->lotes()->getQualifiedForeignKeyName());
        $this->assertSame('9223372036854775808', (new DetalleCompra)->newFromBuilder(['cantidad' => '9223372036854775808'])->cantidad);
        $this->assertSame('18446744073709551615', (new Compra)->newFromBuilder(['id_compra' => '18446744073709551615'])->getKey());
    }

    #[TestWith(['Database\\Seeders\\ProveedorSeeder'])]
    #[TestWith(['Database\\Seeders\\CompraSeeder'])]
    #[TestWith(['Database\\Seeders\\DetalleCompraSeeder'])]
    public function test_seeders_refuse_to_run_without_the_explicit_private_context(string $class): void
    {
        $this->expectException(\RuntimeException::class);
        (new $class)->run();
    }

    #[TestWith(['INACTIVO', true])]
    #[TestWith(['ACTIVO', false])]
    public function test_inactive_or_disabled_presentations_cannot_be_purchased(string $state, bool $enabled): void
    {
        $p = (new Producto)->newFromBuilder(['id_producto' => 1, 'estado' => 'ACTIVO']);
        $u = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 2, 'id_producto' => 1, 'estado' => $state, 'habilitada_compra' => $enabled]);
        $policy = \Mockery::mock(PoliticaPresentacionService::class);
        $policy->shouldNotReceive('clasificacion');
        $this->expectException(ValidationException::class);
        (new CompraConsultaService($policy))->validarPresentacion($p, $u);
    }

    private function lot(string $code): array
    {
        return ['codigo_lote' => $code, 'fecha_fabricacion' => null, 'fecha_vencimiento' => '2027-12-31', 'id_posicion' => '1', 'cantidad' => '1'];
    }
}
