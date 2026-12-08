<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Rol;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Services\PoliticaPresentacionAlmacenService;
use App\Services\PoliticaPresentacionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

/**
 * Flujo completo por las mismas rutas que usa el navegador: registrar una compra, recibirla en dos lotes y vender
 * una caja y tabletas sueltas con pago dividido. Corre en SQLite con el esquema del diccionario y con enteros
 * nativos, como la conexión de producción; así se detectan errores como el falso descuadre de la recepción.
 *
 * La política de presentaciones comprueba la identidad del servidor MariaDB, que SQLite no tiene. Por eso se
 * reemplaza por una aprobación explícita de las dos presentaciones del producto de prueba.
 */
class FlujoCompraVentaSqliteTest extends TestCase
{
    use EsquemaCanitoSqlite;

    private User $administrador;

    private int $producto;

    private int $tableta;

    private int $caja;

    private int $posicion;

    private int $proveedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
        $this->sembrar();
        $this->aprobarPresentaciones([$this->caja => ['compra', 'venta'], $this->tableta => ['venta']]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_compra_recepcion_y_venta_con_pago_dividido_dejan_el_inventario_cuadrado(bool $comoVendedor): void
    {
        $this->actingAs($this->administrador);

        $this->get('/compras/nueva')->assertOk();
        $this->getJson('/compras/presentaciones?buscar=Paracetamol')->assertOk()
            ->assertJsonPath('data.0.id', (string) $this->caja)->assertJsonCount(1, 'data');
        $respuesta = $this->post('/compras', ['fecha' => '2026-12-01', 'id_proveedor' => (string) $this->proveedor, 'nro_documento' => 'F-001',
            'detalles' => [['id_unidad_comercial' => (string) $this->caja, 'cantidad' => '3', 'costo_unitario' => '10.50']]]);
        $compra = DB::table('compra')->sole();
        $respuesta->assertRedirect(route('compras.show', $compra->id_compra))->assertSessionHasNoErrors();
        $this->assertSame(['BORRADOR', '31.5000'], [$compra->estado, $compra->monto_total]);
        $detalle = DB::table('detalle_compra')->sole();
        $this->assertSame([3, '10.5000', '31.5000'], [$detalle->cantidad, $detalle->costo_unitario, $detalle->subtotal]);
        $this->assertSame(0, DB::table('lote')->count());

        $this->get('/compras/'.$compra->id_compra.'/recepcion')->assertOk()->assertSee('Confirmar recepción completa');
        $this->post('/compras/'.$compra->id_compra.'/recepcion', ['detalles' => [['id_detalle_compra' => (string) $detalle->id_detalle_compra, 'lotes' => [
            ['codigo_lote' => 'L-TARDE', 'fecha_fabricacion' => '2026-01-10', 'fecha_vencimiento' => '2027-12-31', 'id_posicion' => (string) $this->posicion, 'cantidad' => '2'],
            ['codigo_lote' => 'L-PRONTO', 'fecha_fabricacion' => null, 'fecha_vencimiento' => '2027-06-30', 'id_posicion' => (string) $this->posicion, 'cantidad' => '1'],
        ]]]])->assertRedirect(route('compras.show', $compra->id_compra))->assertSessionHasNoErrors();

        $this->assertSame('CONFIRMADA', DB::table('compra')->value('estado'));
        $this->assertSame(['L-PRONTO' => 10, 'L-TARDE' => 20], DB::table('lote')->orderBy('codigo_lote')->pluck('cantidad_disponible', 'codigo_lote')->all());
        $this->assertSame(['L-PRONTO' => 'ACTIVO', 'L-TARDE' => 'ACTIVO'], DB::table('lote')->orderBy('codigo_lote')->pluck('estado', 'codigo_lote')->all());
        $this->assertSame(3, (int) DB::table('existencia_presentacion')->where('id_unidad_comercial', $this->caja)->sum('cantidad'));
        $this->assertSame(['COMPRA'], DB::table('movimiento_presentacion')->pluck('tipo')->all());
        $this->assertInventarioCuadra(30);
        $this->get('/compras/'.$compra->id_compra)->assertOk()->assertSee('L-TARDE')->assertSee('L-PRONTO');

        $actor = $comoVendedor
            ? User::factory()->for(Rol::factory()->state(['nombre' => 'vendedor']), 'rol')->create()
            : $this->administrador;
        $this->actingAs($actor)->get('/ventas/nueva')->assertOk();
        if ($comoVendedor) {
            $this->get('/ventas/nueva')->assertDontSee('Registrar un cliente nuevo');
            $this->get(route('ventas.metodos-pago.index'))->assertForbidden();
            $this->get(route('catalogo.productos.index'))->assertForbidden();
            $this->get(route('inventario.index'))->assertForbidden();
        }
        $this->getJson('/ventas/presentaciones?buscar=Paracetamol')->assertOk()->assertJsonCount(2, 'data');
        $respuesta = $this->post('/ventas', ['nro_comprobante' => 'CAN-PRUEBA-0001', 'id_cliente' => '', 'detalles' => [
            ['id_unidad_comercial' => (string) $this->caja, 'cantidad' => '1', 'precio_esperado' => '15.0000'],
            ['id_unidad_comercial' => (string) $this->tableta, 'cantidad' => '3', 'precio_esperado' => '1.6000'],
        ], 'pagos' => [
            ['medio' => 'EFECTIVO', 'monto' => '10', 'referencia_pago' => null],
            ['medio' => 'TARJETA', 'monto' => '9.80', 'referencia_pago' => 'VOUCHER-1'],
        ]]);
        $venta = DB::table('venta')->sole();
        $respuesta->assertRedirect(route('ventas.show', $venta->id_venta))->assertSessionHasNoErrors();
        $this->assertSame((string) $actor->getKey(), (string) $venta->id_usuario);
        $this->get(route('ventas.comprobante', $venta->id_venta))->assertOk();
        $this->assertSame(['CONFIRMADA', '19.8000'], [$venta->estado, $venta->monto_total]);
        $this->assertSame('Cliente no registrado', DB::table('cliente')->where('id_cliente', $venta->id_cliente)->value('nombre'));
        $this->assertSame([[$this->tableta, 3, '1.6000', '4.8000'], [$this->caja, 1, '15.0000', '15.0000']], DB::table('detalle_venta')->orderBy('id_unidad_comercial')->get()
            ->map(static fn (object $d): array => [$d->id_unidad_comercial, $d->cantidad, $d->precio_unitario, $d->subtotal])->all());
        $this->assertSame([['EFECTIVO', '10.0000', null], ['Tarjeta', '9.8000', 'VOUCHER-1']], DB::table('detalle_pago')->join('tipo_pago', 'tipo_pago.id_tipo_pago', '=', 'detalle_pago.id_tipo_pago')
            ->orderBy('detalle_pago.id_detalle_pago')->get()->map(static fn (object $p): array => [$p->nombre, $p->monto, $p->referencia_pago])->all());

        $this->assertSame(13, (int) DB::table('detalle_venta_lote')->sum('cantidad'), 'Una caja (10 tabletas) y 3 tabletas sueltas, en unidades base.');
        $this->assertSame(['APERTURA', 'COMPRA', 'VENTA'], DB::table('movimiento_presentacion')->orderBy('tipo')->pluck('tipo')->all());
        $this->assertSame(['L-PRONTO' => 0, 'L-TARDE' => 17], DB::table('lote')->orderBy('codigo_lote')->pluck('cantidad_disponible', 'codigo_lote')->all(),
            'La caja sale del lote que vence antes (FEFO) y las tabletas, de abrir una caja del otro lote.');
        $this->assertInventarioCuadra(17);

        $this->get('/ventas/'.$venta->id_venta)->assertOk()->assertSee('19.80')->assertSee('9.80')->assertSee('VOUCHER-1');
        $inventario = $this->get('/inventario/productos/'.$this->producto);
        if ($comoVendedor) {
            $inventario->assertForbidden();
        } else {
            $inventario->assertOk()->assertSee('L-TARDE');
        }

        $this->post('/ventas', ['nro_comprobante' => 'CAN-PRUEBA-0001', 'id_cliente' => '', 'detalles' => [
            ['id_unidad_comercial' => (string) $this->caja, 'cantidad' => '1', 'precio_esperado' => '15.0000'],
            ['id_unidad_comercial' => (string) $this->tableta, 'cantidad' => '3', 'precio_esperado' => '1.6000'],
        ], 'pagos' => [
            ['medio' => 'EFECTIVO', 'monto' => '10', 'referencia_pago' => null],
            ['medio' => 'TARJETA', 'monto' => '9.80', 'referencia_pago' => 'VOUCHER-1'],
        ]])->assertRedirect(route('ventas.show', $venta->id_venta));
        $this->assertSame(1, DB::table('venta')->count(), 'Reintentar el mismo comprobante no repite la venta.');
        $this->assertInventarioCuadra(17);
    }

    #[TestWith(['caja'])]
    #[TestWith(['caja_blister'])]
    public function test_el_alta_crea_el_empaque_inactivo_y_con_sus_destinos(string $tipo): void
    {
        $original = Producto::query()->findOrFail($this->producto);
        $empaque = $tipo === 'caja'
            ? ['tipo' => $tipo, 'unidades_por_caja' => '12']
            : ['tipo' => $tipo, 'blisteres_por_caja' => '3', 'unidades_por_blister' => '10'];
        $this->actingAs($this->administrador);
        $respuesta = $this->post('/catalogo/productos', [
            'nombre' => 'Producto con empaque', 'concentracion' => '500 mg', 'contenido' => 'Contenido de prueba',
            'id_categoria' => $original->id_categoria, 'id_forma_farmaceutica' => $original->id_forma_farmaceutica,
            'id_medida' => $original->id_medida, 'stock_minimo' => '3', 'estado' => 'ACTIVO', 'requiere_vencimiento' => '1',
            'base' => ['nombre' => $tipo === 'caja' ? 'Frasco' : 'Tableta', 'sigla' => 'UN'],
            'empaque' => $empaque,
        ])->assertSessionHasNoErrors();

        $producto = Producto::query()->where('nombre', 'Producto con empaque')->sole();
        $respuesta->assertRedirect(route('catalogo.productos.show', $producto));
        $unidades = $producto->unidadesComerciales()->orderBy('factor_conversion_base')->get()->all();
        $this->assertSame($tipo === 'caja' ? ['1', '12'] : ['1', '10', '30'], array_map(
            static fn (UnidadComercial $unidad): string => (string) $unidad->factor_conversion_base,
            $unidades,
        ));
        foreach (array_slice($unidades, 1) as $index => $unidad) {
            $this->assertSame((string) $unidades[$index]->getKey(), (string) $unidad->id_unidad_fraccionamiento);
            $this->assertSame('INACTIVO', $unidad->estado);
            $this->assertFalse($unidad->habilitada_compra);
            $this->assertFalse($unidad->habilitada_venta);
        }
        $this->getJson(route('compras.presentaciones', ['buscar' => 'Producto con empaque']))->assertOk()->assertJsonCount(0, 'data');
    }

    #[TestWith([30, 10, '2', 2])]
    #[TestWith([10, 5, '0', 2])]
    public function test_la_ficha_muestra_cajas_blisteres_y_tabletas_que_quedan_tras_fraccionar(int $porCaja, int $porBlister, string $blisteresRestantes, int $aperturas): void
    {
        $blister = DB::table('unidad_comercial')->insertGetId([
            'nombre' => 'Blíster x '.$porBlister, 'sigla' => 'BL', 'estado' => 'ACTIVO', 'factor_conversion_base' => $porBlister,
            'precio_venta' => '15.0000', 'habilitada_compra' => 0, 'habilitada_venta' => 1,
            'id_producto' => $this->producto, 'es_unidad_base' => 0, 'id_unidad_fraccionamiento' => $this->tableta,
        ]);
        DB::table('unidad_comercial')->where('id_unidad_comercial', $this->caja)->update([
            'nombre' => 'Caja x '.$porCaja, 'factor_conversion_base' => $porCaja,
            'precio_venta' => '42.0000', 'id_unidad_fraccionamiento' => $blister,
        ]);
        $this->aprobarPresentaciones([
            $this->caja => ['compra', 'venta'],
            $blister => ['venta'],
            $this->tableta => ['venta'],
        ]);
        $this->actingAs($this->administrador);

        $urlPrecio = route('catalogo.unidades.update', ['producto' => $this->producto, 'unidad' => $this->tableta]);
        $datosBase = ['nombre' => 'Tableta', 'sigla' => 'TAB', 'factor_conversion_base' => '1', 'estado' => 'ACTIVO',
            'habilitada_compra' => '0', 'habilitada_venta' => '1', 'precio_venta' => '2'];
        $this->get(route('catalogo.unidades.edit', [$this->producto, $this->tableta]))->assertOk()->assertSee('Calcular y guardar');
        $this->patch($urlPrecio, $datosBase)->assertSessionHasNoErrors();
        $this->assertSame('42.0000', UnidadComercial::findOrFail($this->caja)->precio_venta);
        $this->patch($urlPrecio, ['calcular_precios' => '1', 'precio_venta' => '99999999999999'] + $datosBase)
            ->assertSessionHasErrors('precio_venta');
        $this->assertSame('15.0000', UnidadComercial::findOrFail($blister)->precio_venta);
        $this->patch($urlPrecio, ['calcular_precios' => '1'] + $datosBase)->assertSessionHasNoErrors();
        $this->assertSame(($porBlister * 2).'.0000', UnidadComercial::findOrFail($blister)->precio_venta);
        $this->assertSame(($porCaja * 2).'.0000', UnidadComercial::findOrFail($this->caja)->precio_venta);

        $respuesta = $this->post('/compras', [
            'fecha' => '2026-12-01', 'id_proveedor' => (string) $this->proveedor, 'nro_documento' => 'F-PRESENTACIONES',
            'detalles' => [['id_unidad_comercial' => (string) $this->caja, 'cantidad' => '2', 'costo_unitario' => '30.00']],
        ]);
        $compra = DB::table('compra')->sole();
        $detalle = DB::table('detalle_compra')->sole();
        $respuesta->assertRedirect(route('compras.show', $compra->id_compra))->assertSessionHasNoErrors();

        $this->post(route('compras.recepcion.store', $compra->id_compra), [
            'detalles' => [['id_detalle_compra' => (string) $detalle->id_detalle_compra, 'lotes' => [[
                'codigo_lote' => 'L-CAJAS', 'fecha_fabricacion' => null, 'fecha_vencimiento' => '2035-06-30',
                'id_posicion' => (string) $this->posicion, 'cantidad' => '2',
            ]]]],
        ])->assertRedirect(route('compras.show', $compra->id_compra))->assertSessionHasNoErrors();

        $this->getJson(route('compras.presentaciones'))->assertOk()->assertJsonPath('data.0.id', (string) $this->caja);
        $this->getJson(route('compras.presentaciones', ['buscar' => 'caja paracet']))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $this->caja);
        $lista = $this->getJson(route('ventas.presentaciones'))->assertOk()->assertJsonCount(3, 'data')->json('data');
        $ofertas = collect($lista)->keyBy('id');
        $this->assertSame((string) (2 * $porCaja), $ofertas[$this->tableta]['stock_vendible']);
        $this->assertSame('0', $ofertas[$this->tableta]['stock_directo']);
        $this->assertSame((string) intdiv(2 * $porCaja, $porBlister), $ofertas[$blister]['stock_vendible']);
        $this->assertSame('2', $ofertas[$this->caja]['stock_vendible']);
        $this->assertSame('2', $ofertas[$this->caja]['stock_directo']);
        $this->getJson(route('ventas.presentaciones', ['buscar' => 'Paracet Blís']))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $blister);
        $this->getJson(route('ventas.presentaciones', ['buscar' => '%']))->assertOk()->assertJsonCount(0, 'data');
        $respuesta = $this->post('/ventas', [
            'nro_comprobante' => 'V-PRESENTACIONES', 'id_cliente' => '',
            'detalles' => [['id_unidad_comercial' => (string) $this->tableta, 'cantidad' => '7', 'precio_esperado' => '2.0000']],
            'pagos' => [['medio' => 'EFECTIVO', 'monto' => '14.00', 'referencia_pago' => null]],
        ]);
        $venta = DB::table('venta')->sole();
        $respuesta->assertRedirect(route('ventas.show', $venta->id_venta))->assertSessionHasNoErrors();

        $this->assertSame($aperturas, DB::table('movimiento_presentacion')->where('tipo', 'APERTURA')->count());
        $this->assertInventarioCuadra(2 * $porCaja - 7);
        $this->assertSame('14.0000', $venta->monto_total);
        $this->getJson(route('ventas.presentaciones', ['buscar' => 'Tableta']))->assertOk()
            ->assertJsonPath('data.0.stock_vendible', (string) (2 * $porCaja - 7))->assertJsonPath('data.0.stock_directo', '3');
        $this->get(route('catalogo.productos.show', $this->producto))->assertOk()
            ->assertSee('Existencia física')->assertSee('Caja x '.$porCaja)->assertSee('Blíster x '.$porBlister)
            ->assertViewHas('existencias', fn (array $existencias): bool => [
                $existencias[$this->caja]['cantidad'], $existencias[$blister]['cantidad'], $existencias[$this->tableta]['cantidad'],
            ] === ['1', $blisteresRestantes, '3']);
    }

    public function test_una_venta_sin_stock_suficiente_no_deja_registros_parciales(): void
    {
        $this->actingAs($this->administrador);

        $this->from('/ventas/nueva')->post('/ventas', ['nro_comprobante' => 'CAN-PRUEBA-0002', 'id_cliente' => '', 'detalles' => [
            ['id_unidad_comercial' => (string) $this->caja, 'cantidad' => '1', 'precio_esperado' => '15.0000'],
        ], 'pagos' => [['medio' => 'EFECTIVO', 'monto' => '15', 'referencia_pago' => null]]])
            ->assertRedirect('/ventas/nueva')->assertSessionHasErrors();

        foreach (['venta', 'detalle_venta', 'detalle_venta_lote', 'detalle_pago', 'movimiento_presentacion'] as $tabla) {
            $this->assertSame(0, DB::table($tabla)->count(), $tabla);
        }
    }

    /** Las existencias por presentación, convertidas a tabletas, coinciden con lo disponible en cada lote. */
    private function assertInventarioCuadra(int $tabletas): void
    {
        $this->assertSame($tabletas, (int) DB::table('lote')->sum('cantidad_disponible'));
        foreach (DB::table('lote')->get() as $lote) {
            $enPresentaciones = DB::table('existencia_presentacion')->join('unidad_comercial', 'unidad_comercial.id_unidad_comercial', '=', 'existencia_presentacion.id_unidad_comercial')
                ->where('existencia_presentacion.id_lote', $lote->id_lote)->get()
                ->sum(static fn (object $e): int => $e->cantidad * $e->factor_conversion_base);
            $this->assertSame($lote->cantidad_disponible, $enPresentaciones, 'Lote '.$lote->codigo_lote);
        }
    }

    private function sembrar(): void
    {
        $rol = DB::table('rol')->insertGetId(['nombre' => 'Administrador', 'estado' => 'ACTIVO']);
        $empleado = DB::table('empleado')->insertGetId(['nombre' => 'Ana', 'paterno' => 'Prueba', 'sueldo' => '1000.0000', 'fecha_contratacion' => '2026-01-01',
            'ci' => 'CI-PRUEBA', 'estado' => 'ACTIVO']);
        $usuario = DB::table('usuario')->insertGetId(['login' => 'admin.prueba', 'password' => Hash::make('secreta'), 'estado' => 'ACTIVO',
            'fecha_creacion' => '2026-01-01 08:00:00', 'id_empleado' => $empleado, 'id_rol' => $rol]);
        $this->administrador = User::query()->findOrFail($usuario);

        $categoria = DB::table('categoria')->insertGetId(['nombre' => 'Analgésicos', 'estado' => 'ACTIVO']);
        $forma = DB::table('forma_farmaceutica')->insertGetId(['nombre' => 'Tableta']);
        $medida = DB::table('umedida')->insertGetId(['nombre' => 'Miligramo', 'sigla' => 'mg']);
        $this->producto = DB::table('producto')->insertGetId(['nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'contenido' => '500',
            'estado' => 'ACTIVO', 'stock_minimo' => 0, 'id_categoria' => $categoria, 'id_forma_farmaceutica' => $forma, 'id_medida' => $medida, 'requiere_vencimiento' => 1]);
        $this->tableta = DB::table('unidad_comercial')->insertGetId(['nombre' => 'Tableta', 'sigla' => 'TAB', 'estado' => 'ACTIVO', 'factor_conversion_base' => 1,
            'precio_venta' => '1.6000', 'habilitada_compra' => 0, 'habilitada_venta' => 1, 'id_producto' => $this->producto, 'es_unidad_base' => 1]);
        $this->caja = DB::table('unidad_comercial')->insertGetId(['nombre' => 'Caja x 10', 'sigla' => 'CJ', 'estado' => 'ACTIVO', 'factor_conversion_base' => 10,
            'precio_venta' => '15.0000', 'habilitada_compra' => 1, 'habilitada_venta' => 1, 'id_producto' => $this->producto, 'es_unidad_base' => 0,
            'id_unidad_fraccionamiento' => $this->tableta]);

        $estante = DB::table('estante')->insertGetId(['codigo' => 'E1', 'ubicacion' => 'Mostrador']);
        $fila = DB::table('fila')->insertGetId(['codigo' => 'F1', 'id_estante' => $estante]);
        $this->posicion = DB::table('posicion')->insertGetId(['codigo' => 'P1', 'id_fila' => $fila]);
        $this->proveedor = DB::table('proveedor')->insertGetId(['nombre' => 'Distribuidora Prueba']);
        DB::table('tipo_pago')->insert([['nombre' => 'EFECTIVO', 'estado' => 'ACTIVO'], ['nombre' => 'Tarjeta', 'estado' => 'ACTIVO']]);
    }

    /** @param array<int, list<string>> $operaciones */
    private function aprobarPresentaciones(array $operaciones): void
    {
        $this->app->instance(PoliticaPresentacionService::class, new class($this->app->make(PoliticaPresentacionAlmacenService::class), $operaciones) extends PoliticaPresentacionService
        {
            /** @param array<int, list<string>> $operaciones */
            public function __construct(PoliticaPresentacionAlmacenService $almacen, private readonly array $operaciones)
            {
                parent::__construct($almacen);
            }

            public function clasificacion(Producto $producto, UnidadComercial $unidad, UnidadComercial $base): ?array
            {
                $operaciones = $this->operaciones[(int) $unidad->getKey()] ?? null;
                if ($operaciones === null || (string) $unidad->id_producto !== (string) $producto->getKey()) {
                    return null;
                }

                return ['version' => '1.0.0', 'tipo_envase_primario' => 'tableta', 'operaciones' => $operaciones,
                    'permite_fraccionamiento' => $unidad->id_unidad_fraccionamiento !== null];
            }
        });
    }
}
