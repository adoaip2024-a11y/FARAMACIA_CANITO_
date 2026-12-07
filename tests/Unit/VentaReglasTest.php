<?php

namespace Tests\Unit;

use App\Models\Cliente;
use App\Models\DetalleVenta;
use App\Models\DetalleVentaLote;
use App\Models\Lote;
use App\Models\TipoPago;
use App\Models\UnidadComercial;
use App\Models\Venta;
use App\Services\ClienteVentaService;
use App\Services\VentaConfirmacionService;
use App\Services\VentaPagoService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class VentaReglasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (): MySqlConnection => new MySqlConnection(static fn () => throw new LogicException('PDO prohibido en las reglas offline.'), ':memory:', '', ['name' => $name]));
        }
    }

    public function test_payment_ids_are_resolved_from_real_names_without_hardcoded_ids(): void
    {
        $map = app(VentaPagoService::class)->mapear($this->types());
        $this->assertSame('37', (string) $map['EFECTIVO']->getKey());
        $this->assertSame('99', (string) $map['QR']->getKey());
        $mixed = app(VentaPagoService::class)->validar([['medio' => 'QR', 'monto' => '5.25', 'referencia_pago' => ' Q-1 '], ['medio' => 'EFECTIVO', 'monto' => '2.50']], '7.7500', $map);
        $this->assertSame(['EFECTIVO', 'QR'], array_keys($mixed));
        $this->assertSame('Q-1', $mixed['QR']['referencia_pago']);
    }

    #[TestWith(['EFECTIVO'])]
    #[TestWith(['QR'])]
    public function test_single_full_payment_is_supported(string $code): void
    {
        $this->assertSame('7.7500', app(VentaPagoService::class)->validar([['medio' => $code, 'monto' => '7.7500']], '7.7500', app(VentaPagoService::class)->mapear($this->types()))[$code]['monto']);
    }

    #[TestWith(['partial'])]
    #[TestWith(['excess'])]
    #[TestWith(['zero'])]
    #[TestWith(['credit'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['empty'])]
    public function test_invalid_payment_sets_are_rejected(string $case): void
    {
        $rows = [['medio' => 'EFECTIVO', 'monto' => match ($case) {
            'partial' => '7','excess' => '8','zero' => '0',default => '7.75'
        }]];
        if ($case === 'credit') {
            $rows[0]['medio'] = 'CREDITO';
        }
        if ($case === 'duplicate') {
            $rows[] = $rows[0];
        }
        if ($case === 'empty') {
            $rows = [];
        }
        $this->expectException(ValidationException::class);
        app(VentaPagoService::class)->validar($rows, '7.7500', app(VentaPagoService::class)->mapear($this->types()));
    }

    #[TestWith(['missing'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['duplicate-spacing'])]
    public function test_missing_or_ambiguous_payment_catalog_stops_sales(string $case): void
    {
        $types = match ($case) {
            'missing' => [],
            'duplicate' => [...$this->types(), (new TipoPago)->newFromBuilder(['id_tipo_pago' => 999, 'nombre' => ' EFECTIVO ', 'estado' => 'ACTIVO'])],
            'duplicate-spacing' => [...$this->types(), $this->type(5, 'Tarjeta  de débito'), $this->type(6, ' TARJETA DE DÉBITO', 'INACTIVO')],
        };
        $this->expectException(ValidationException::class);
        app(VentaPagoService::class)->mapear($types);
    }

    public function test_any_registered_active_method_pays_alone_or_split_with_another(): void
    {
        $service = app(VentaPagoService::class);
        $map = $service->mapear([$this->type(8, 'Transferencia'), ...$this->types(), $this->type(5, ' Tarjeta  de débito ')]);
        $this->assertSame(['EFECTIVO', 'QR', 'TARJETA DE DÉBITO', 'TRANSFERENCIA'], array_map('strval', array_keys($map)));

        $single = $service->validar([['medio' => 'TARJETA DE DÉBITO', 'monto' => '7.75', 'referencia_pago' => ' VOUCHER-1 ']], '7.7500', $map);
        $this->assertSame(['TARJETA DE DÉBITO' => ['medio' => 'TARJETA DE DÉBITO', 'monto' => '7.7500', 'referencia_pago' => 'VOUCHER-1']], $single);
        $split = $service->validar([['medio' => 'transferencia', 'monto' => '5'], ['medio' => 'EFECTIVO', 'monto' => '2.75']], '7.7500', $map);
        $this->assertSame(['EFECTIVO', 'TRANSFERENCIA'], array_keys($split));
        $this->assertSame('5', (string) $map['TARJETA DE DÉBITO']->getKey());
    }

    #[TestWith(['inactive'])]
    #[TestWith(['unregistered'])]
    #[TestWith(['three-lines'])]
    #[TestWith(['same-method-twice'])]
    #[TestWith(['blank-method'])]
    public function test_payments_outside_the_active_catalog_or_beyond_two_methods_are_rejected(string $case): void
    {
        $service = app(VentaPagoService::class);
        $map = $service->mapear([...$this->types(), $this->type(5, 'Tarjeta', 'INACTIVO'), $this->type(8, 'Transferencia')]);
        $rows = match ($case) {
            'inactive' => [['medio' => 'TARJETA', 'monto' => '7.75']],
            'unregistered' => [['medio' => 'CHEQUE', 'monto' => '7.75']],
            'three-lines' => [['medio' => 'EFECTIVO', 'monto' => '1'], ['medio' => 'QR', 'monto' => '1'], ['medio' => 'TRANSFERENCIA', 'monto' => '5.75']],
            'same-method-twice' => [['medio' => 'QR', 'monto' => '1'], ['medio' => ' qr ', 'monto' => '6.75']],
            'blank-method' => [['medio' => '   ', 'monto' => '7.75']],
        };

        $this->expectException(ValidationException::class);
        $service->validar($rows, '7.7500', $map);
    }

    public function test_method_labels_keep_cash_and_qr_familiar_and_other_names_as_registered(): void
    {
        $this->assertSame('Efectivo', VentaPagoService::etiqueta($this->type(1, ' EFECTIVO ')));
        $this->assertSame('QR', VentaPagoService::etiqueta($this->type(2, 'qr')));
        $this->assertSame('Tarjeta de débito', VentaPagoService::etiqueta($this->type(3, ' Tarjeta   de débito ')));
        $this->assertSame('TARJETA DE DÉBITO', VentaPagoService::codigo($this->type(3, ' Tarjeta   de débito ')));
        $this->assertNull(VentaPagoService::normalizarCodigo('   '));
    }

    public function test_unknown_customer_has_no_invented_document_number(): void
    {
        $c = (new Cliente)->newFromBuilder(['id_cliente' => '9', 'nombre' => 'Cliente no registrado', 'apellido' => null, 'ci' => null, 'telefono' => null, 'direccion' => null]);
        $this->assertTrue(app(ClienteVentaService::class)->esNoRegistrado($c));
        $c->ci = 'NO_DEBE_INVENTARSE';
        $this->assertFalse(app(ClienteVentaService::class)->esNoRegistrado($c));
    }

    public function test_customer_creation_requires_the_sale_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(ClienteVentaService::class)->resolver(null);
    }

    #[TestWith(['empty'])]
    #[TestWith(['zero'])]
    #[TestWith(['fraction'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['price'])]
    public function test_invalid_cart_is_rejected_before_sql(string $case): void
    {
        $data = [['id_unidad_comercial' => '2', 'cantidad' => '1', 'precio_esperado' => '1.0000']];
        if ($case === 'empty') {
            $data = [];
        }
        if ($case === 'zero') {
            $data[0]['cantidad'] = '0';
        }
        if ($case === 'fraction') {
            $data[0]['cantidad'] = '0.5';
        }
        if ($case === 'duplicate') {
            $data[] = $data[0];
        }
        if ($case === 'price') {
            $data[0]['precio_esperado'] = '0';
        }
        $this->expectException(ValidationException::class);
        app(VentaConfirmacionService::class)->normalizarDetalles($data);
    }

    public function test_sale_primary_key_preserves_unsigned_precision(): void
    {
        $this->assertSame('venta', (new Venta)->getTable());
        $this->assertSame('id_venta', (new Venta)->getKeyName());
        $this->assertFalse((new Venta)->timestamps);
        $this->assertSame('18446744073709551615', (new Venta)->newFromBuilder(['id_venta' => '18446744073709551615'])->getKey());
        $this->assertSame('id_cliente', (new Venta)->cliente()->getForeignKeyName());
        $this->assertSame('detalle_pago.id_venta', (new Venta)->pagos()->getQualifiedForeignKeyName());
    }

    public function test_allocation_factory_requires_a_documented_existing_lot(): void
    {
        $guard = DetalleVentaLote::factory()->definition()['id_lote'];
        $this->expectException(LogicException::class);
        $guard();
    }

    public function test_allocation_factory_keeps_the_detail_and_lot_in_the_same_product(): void
    {
        $detail = (new DetalleVenta)->newFromBuilder(['id_detalle_venta' => '19']);
        $detail->setRelation('unidadComercial', (new UnidadComercial)->newFromBuilder(['id_producto' => '7']));
        $lot = (new Lote)->newFromBuilder(['id_lote' => '41', 'id_producto' => '7']);
        $allocation = DetalleVentaLote::factory()->paraAsignacion($detail, $lot, '10')->make();
        $this->assertSame('19', $allocation->id_detalle_venta);
        $this->assertSame('41', $allocation->id_lote);
        $this->assertSame('10', $allocation->cantidad);
    }

    public function test_allocation_factory_rejects_a_different_product_before_sql(): void
    {
        $detail = (new DetalleVenta)->newFromBuilder(['id_detalle_venta' => '19']);
        $detail->setRelation('unidadComercial', (new UnidadComercial)->newFromBuilder(['id_producto' => '7']));
        $lot = (new Lote)->newFromBuilder(['id_lote' => '41', 'id_producto' => '8']);
        $this->expectException(\InvalidArgumentException::class);
        DetalleVentaLote::factory()->paraAsignacion($detail, $lot, '10');
    }

    private function type(int $id, string $name, string $state = 'ACTIVO'): TipoPago
    {
        return (new TipoPago)->newFromBuilder(['id_tipo_pago' => $id, 'nombre' => $name, 'estado' => $state]);
    }

    private function types(): array
    {
        return [(new TipoPago)->newFromBuilder(['id_tipo_pago' => 37, 'nombre' => 'Efectivo', 'estado' => 'ACTIVO']), (new TipoPago)->newFromBuilder(['id_tipo_pago' => 99, 'nombre' => 'QR', 'estado' => 'ACTIVO'])];
    }
}
