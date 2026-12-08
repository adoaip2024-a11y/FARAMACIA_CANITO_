<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

/**
 * Comprobante de venta en hoja A4: se consulta en pantalla y se guarda como PDF desde el navegador.
 * Corre en SQLite con el esquema del diccionario; solo lee la venta ya registrada.
 */
class ComprobanteVentaTest extends TestCase
{
    use EsquemaCanitoSqlite;

    private User $administrador;

    private int $venta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:15:00', 'America/La_Paz'));
        $this->administrador = User::factory()->create();
        $this->administrador->empleado->update(['nombre' => 'Ana', 'paterno' => 'Prueba', 'materno' => null]);
        $this->venta = $this->sembrarVenta((int) $this->administrador->getKey());
    }

    public function test_the_receipt_shows_the_sale_on_an_a4_sheet_ready_to_save_as_pdf(): void
    {
        $response = $this->actingAs($this->administrador)->get(route('ventas.comprobante', $this->venta));

        $response->assertOk()->assertViewIs('ventas.comprobante')
            ->assertSee('<title>Comprobante CAN-PRUEBA-0001 · FARMACIA CANITO</title>', false)
            ->assertSeeInOrder(['FARMACIA CANITO', 'Comprobante de venta', 'CAN-PRUEBA-0001', '07/12/2026', '09:30:00'])
            ->assertSeeInOrder(['Cliente', 'María Quispe', 'CI', '1234567', 'Atendido por', 'Ana Prueba'])
            ->assertSeeInOrder(['Paracetamol 500 mg', 'Caja x 10', 'Lote L-PRONTO · vence 30/06/2027', '15.00', '15.00',
                'Paracetamol 500 mg', 'Tableta', 'Lote L-TARDE · vence 31/12/2027', '1.60', '4.80', 'Total Bs', '19.80'])
            ->assertSeeInOrder(['Forma de pago', 'EFECTIVO', '—', '10.00', 'Tarjeta', 'VOUCHER-1', '9.80'])
            ->assertSee('No reemplaza a la factura. Emitido el 07/12/2026 a las 10:15.')
            ->assertSee('Guardar como PDF')->assertSee('data-print', false)
            ->assertSee(route('ventas.show', $this->venta))
            ->assertDontSee('19.8000')->assertDontSee('1.6000')->assertDontSee('no es válido');
    }

    public function test_a_cancelled_sale_says_its_receipt_is_not_valid(): void
    {
        DB::table('venta')->where('id_venta', $this->venta)->update(['estado' => 'CANCELADA']);

        $this->actingAs($this->administrador)->get(route('ventas.comprobante', $this->venta))
            ->assertOk()->assertSee('Esta venta está en estado CANCELADA. Este comprobante no es válido.');
    }

    public function test_the_sale_detail_links_to_its_receipt(): void
    {
        $this->actingAs($this->administrador)->get(route('ventas.show', $this->venta))
            ->assertOk()->assertSeeInOrder(['Ver comprobante'])->assertSee(route('ventas.comprobante', $this->venta));
    }

    public function test_el_vendedor_solo_puede_consultar_sus_propias_ventas(): void
    {
        $this->get(route('ventas.comprobante', $this->venta))->assertRedirectToRoute('login');

        $vendedor = User::factory()->for(Rol::factory(), 'rol')->create();
        $this->actingAs($vendedor)->get(route('ventas.comprobante', $this->venta))->assertNotFound();
        $this->get(route('ventas.show', $this->venta))->assertNotFound();
        $this->get(route('ventas.index', ['id_usuario' => $this->administrador->getKey()]))->assertOk()
            ->assertViewHas('ventas', fn ($ventas): bool => $ventas->total() === 0);
        DB::table('venta')->where('id_venta', $this->venta)->update(['id_usuario' => $vendedor->getKey()]);
        $this->get(route('ventas.comprobante', $this->venta))->assertOk()->assertSee('Guardar como PDF')->assertSee('data-print', false);
        $this->get(route('ventas.index'))->assertOk()->assertViewHas('ventas', fn ($ventas): bool => $ventas->total() === 1);
        $this->actingAs(User::factory()->for($vendedor->rol, 'rol')->create());
        $this->get(route('ventas.comprobante', $this->venta))->assertNotFound();
        $this->get(route('ventas.show', $this->venta))->assertNotFound();
        $this->get(route('ventas.index'))->assertOk()->assertViewHas('ventas', fn ($ventas): bool => $ventas->total() === 0);

        $this->actingAs($this->administrador)->get('/ventas/999/comprobante')->assertNotFound();
        $this->get('/ventas/abc/comprobante')->assertNotFound();
    }

    /** Venta de una caja y tres tabletas sueltas de dos lotes, pagada en efectivo y con tarjeta. */
    private function sembrarVenta(int $usuario): int
    {
        $categoria = DB::table('categoria')->insertGetId(['nombre' => 'Analgésicos', 'estado' => 'ACTIVO']);
        $forma = DB::table('forma_farmaceutica')->insertGetId(['nombre' => 'Tableta']);
        $medida = DB::table('umedida')->insertGetId(['nombre' => 'Miligramo', 'sigla' => 'mg']);
        $producto = DB::table('producto')->insertGetId(['nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'contenido' => '500',
            'estado' => 'ACTIVO', 'stock_minimo' => 0, 'id_categoria' => $categoria, 'id_forma_farmaceutica' => $forma, 'id_medida' => $medida, 'requiere_vencimiento' => 1]);
        $tableta = DB::table('unidad_comercial')->insertGetId(['nombre' => 'Tableta', 'sigla' => 'TAB', 'estado' => 'ACTIVO', 'factor_conversion_base' => 1,
            'precio_venta' => '1.6000', 'habilitada_compra' => 0, 'habilitada_venta' => 1, 'id_producto' => $producto, 'es_unidad_base' => 1]);
        $caja = DB::table('unidad_comercial')->insertGetId(['nombre' => 'Caja x 10', 'sigla' => 'CJ', 'estado' => 'ACTIVO', 'factor_conversion_base' => 10,
            'precio_venta' => '15.0000', 'habilitada_compra' => 1, 'habilitada_venta' => 1, 'id_producto' => $producto, 'es_unidad_base' => 0, 'id_unidad_fraccionamiento' => $tableta]);
        $estante = DB::table('estante')->insertGetId(['codigo' => 'E1', 'ubicacion' => 'Mostrador']);
        $fila = DB::table('fila')->insertGetId(['codigo' => 'F1', 'id_estante' => $estante]);
        $posicion = DB::table('posicion')->insertGetId(['codigo' => 'P1', 'id_fila' => $fila]);
        $pronto = DB::table('lote')->insertGetId(['codigo_lote' => 'L-PRONTO', 'fecha_vencimiento' => '2027-06-30', 'cantidad_disponible' => 0,
            'cantidad_inicial' => 10, 'estado' => 'ACTIVO', 'id_posicion' => $posicion, 'id_producto' => $producto]);
        $tarde = DB::table('lote')->insertGetId(['codigo_lote' => 'L-TARDE', 'fecha_vencimiento' => '2027-12-31', 'cantidad_disponible' => 17,
            'cantidad_inicial' => 20, 'estado' => 'ACTIVO', 'id_posicion' => $posicion, 'id_producto' => $producto]);
        $cliente = DB::table('cliente')->insertGetId(['nombre' => 'María', 'apellido' => 'Quispe', 'ci' => '1234567']);
        $efectivo = DB::table('tipo_pago')->insertGetId(['nombre' => 'EFECTIVO', 'estado' => 'ACTIVO']);
        $tarjeta = DB::table('tipo_pago')->insertGetId(['nombre' => 'Tarjeta', 'estado' => 'ACTIVO']);

        $venta = DB::table('venta')->insertGetId(['fecha' => '2026-12-07', 'hora' => '09:30:00', 'monto_total' => '19.8000',
            'nro_comprobante' => 'CAN-PRUEBA-0001', 'estado' => 'CONFIRMADA', 'id_usuario' => $usuario, 'id_cliente' => $cliente]);
        foreach ([[$caja, 1, '15.0000', '15.0000', $pronto, 10], [$tableta, 3, '1.6000', '4.8000', $tarde, 3]] as [$unidad, $cantidad, $precio, $subtotal, $lote, $base]) {
            $detalle = DB::table('detalle_venta')->insertGetId(['cantidad' => $cantidad, 'precio_unitario' => $precio, 'subtotal' => $subtotal,
                'id_venta' => $venta, 'id_unidad_comercial' => $unidad]);
            DB::table('detalle_venta_lote')->insert(['cantidad' => $base, 'id_detalle_venta' => $detalle, 'id_lote' => $lote]);
        }
        DB::table('detalle_pago')->insert([
            ['monto' => '10.0000', 'fecha_pago' => '2026-12-07 13:30:00', 'referencia_pago' => null, 'id_tipo_pago' => $efectivo, 'id_venta' => $venta],
            ['monto' => '9.8000', 'fecha_pago' => '2026-12-07 13:30:00', 'referencia_pago' => 'VOUCHER-1', 'id_tipo_pago' => $tarjeta, 'id_venta' => $venta],
        ]);

        return $venta;
    }
}
