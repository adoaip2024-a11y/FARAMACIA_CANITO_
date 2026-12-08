<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\DetallePago;
use App\Models\DetalleVenta;
use App\Models\Empleado;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\TipoPago;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Models\Venta;
use App\Services\ClienteVentaService;
use App\Services\VentaConfirmacionService;
use App\Services\VentaConsultaService;
use App\Services\VentaPagoService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class VentasHttpTest extends TestCase
{
    private ?string $maintenanceHash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maintenanceHash = is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null;
        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (): MySqlConnection => new MySqlConnection(static fn () => throw new LogicException('PDO prohibido en HTTP offline.'), ':memory:', '', ['name' => $name]));
        }
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->maintenanceHash, is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null);
        parent::tearDown();
    }

    public static function endpoints(): iterable
    {
        foreach ([['GET', '/ventas'], ['GET', '/ventas/nueva'], ['GET', '/ventas/presentaciones'], ['GET', '/ventas/clientes'], ['GET', '/ventas/10'], ['GET', '/ventas/10/comprobante'], ['POST', '/ventas']] as $route) {
            yield $route;
        }
    }

    #[DataProvider('endpoints')]
    public function test_sales_routes_require_an_active_sales_role(string $method, string $path): void
    {
        $this->json($method, $path)->assertUnauthorized();
        $this->actingAs($this->account('Auxiliar'))->json($method, $path)->assertForbidden();
    }

    public function test_sales_history_passes_filters_and_renders_client_and_total(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('listar')->once()->with(Mockery::type(User::class), Mockery::on(static fn (array $f): bool => $f['estado'] === 'CONFIRMADA' && $f['hasta'] === '2026-11-28'), 1)
            ->andReturn(new LengthAwarePaginator(new Collection([$this->sale()]), 1, 25));
        $this->actingAs($this->account())->get('/ventas?estado=CONFIRMADA&hasta=2026-11-28')->assertOk()->assertSee('Historial de ventas')->assertSee('CAN-PRUEBA')->assertSee('Cliente no registrado')->assertSee('7.75')->assertDontSee('7.7500');
    }

    public function test_sale_form_includes_client_cart_and_all_payment_modes_without_client_totals(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types());
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->once()->andReturn($this->registeredClients());
        $this->actingAs($this->account())->get('/ventas/nueva')->assertOk()->assertSee('data-sale-form', false)->assertSee('Cliente no registrado')
            ->assertSee('Efectivo')->assertSee('Dividir entre dos métodos')->assertSee('FEFO')->assertSee('name="_token"', false)
            ->assertDontSee('name="monto_total"', false)->assertDontSee('name="precio_unitario"', false);
    }

    public function test_sale_form_lists_every_registered_client_in_one_select_without_a_separate_search(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types());
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->once()->andReturn($this->registeredClients());

        $this->actingAs($this->account())->get('/ventas/nueva')->assertOk()
            ->assertSeeInOrder(['<select id="id_cliente" name="id_cliente" data-sale-client', '<option value="">Cliente no registrado</option>',
                '<option value="9" >Ana Quispe · CI 4567890 LP</option>', '<option value="12" >Jorge Flores</option>', '</select>'], false)
            ->assertDontSee('Buscar cliente')->assertDontSee('data-sale-client-search', false)->assertDontSee('data-sale-client-results', false);
    }

    public function test_sale_form_keeps_the_client_chosen_before_a_failed_confirmation(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types());
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->once()->andReturn($this->registeredClients());

        $this->actingAs($this->account())->withSession(['_old_input' => ['id_cliente' => '12']])->get('/ventas/nueva')->assertOk()
            ->assertSee('<option value="12" selected>Jorge Flores</option>', false)->assertSee('<option value="9" >Ana Quispe', false);
    }

    public function test_sales_screens_link_to_client_administration(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('listar')->andReturn(new LengthAwarePaginator(new Collection([$this->sale()]), 1, 25));
        $this->app->make(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types());
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->get('/ventas')->assertOk()->assertSee('href="'.route('ventas.clientes.admin.index').'"', false);
        $this->get('/ventas/nueva')->assertOk()->assertSee('Registrar un cliente nuevo (se abre en otra pestaña)')
            ->assertSee('href="'.route('ventas.clientes.admin.create').'" target="_blank" rel="noopener"', false);
    }

    public function test_sale_form_offers_every_active_payment_method_and_hides_the_inactive_ones(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types(qr: 'INACTIVO', tarjeta: 'ACTIVO'));
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->get('/ventas/nueva')->assertOk()
            ->assertSee('<option value="UNO" selected>Un solo método</option><option value="DIVIDIDO"  >Dividir entre dos métodos</option>', false)
            ->assertSee('<select name="pagos[0][medio]" data-sale-payment-method required><option value="EFECTIVO" selected>Efectivo</option><option value="TARJETA" >Tarjeta</option></select>', false)
            ->assertSee('<select name="pagos[1][medio]" data-sale-payment-method required><option value="EFECTIVO" >Efectivo</option><option value="TARJETA" selected>Tarjeta</option></select>', false)
            ->assertDontSee('value="QR"', false)->assertSee('data-sale-payment-line="1" disabled  hidden', false)
            ->assertSee('data-sale-payment-reference  hidden >Referencia del pago (opcional)<input name="pagos[0][referencia_pago]" maxlength="255" value="" disabled>', false)
            ->assertSee('data-sale-payment-reference >Referencia del pago (opcional)<input name="pagos[1][referencia_pago]"', false)
            ->assertSee('data-sale-complete-remainder  hidden', false)
            ->assertSee('Desactivados en Métodos de pago: QR.')->assertSee('href="'.route('ventas.metodos-pago.index').'">Revisar métodos de pago</a>', false)
            ->assertSee('data-catalog-ready="true"', false);
    }

    public function test_sale_form_restores_a_split_payment_with_any_active_methods(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types(tarjeta: 'ACTIVO'));
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);
        $old = ['pagos' => [['medio' => ' tarjeta ', 'monto' => '5', 'referencia_pago' => 'VOUCHER-1'], ['medio' => 'EFECTIVO', 'monto' => '2.75']]];

        $this->actingAs($this->account())->withSession(['_old_input' => $old])->get('/ventas/nueva')->assertOk()
            ->assertSee('<option value="DIVIDIDO" selected >Dividir entre dos métodos</option>', false)
            ->assertSee('<option value="TARJETA" selected>Tarjeta</option></select></label>', false)
            ->assertSee('name="pagos[0][monto]" data-sale-payment-amount type="text" inputmode="decimal" pattern="(0|[1-9][0-9]*)(\.[0-9]{1,4})?" maxlength="19" required value="5"', false)
            ->assertSee('value="VOUCHER-1"', false)->assertSee('data-sale-payment-line="1"  >', false)
            ->assertSee('<select name="pagos[1][medio]" data-sale-payment-method required><option value="EFECTIVO" selected>Efectivo</option>', false)
            ->assertSee('data-sale-complete-remainder >Completar saldo en el segundo pago</button>', false)->assertDontSee('data-sale-payment-inactive', false);
    }

    public function test_sale_form_replaces_a_previous_inactive_method_and_needs_two_active_methods_to_split(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types(qr: 'INACTIVO'));
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->withSession(['_old_input' => ['pagos' => [['medio' => 'QR', 'monto' => '1'], ['medio' => 'EFECTIVO', 'monto' => '6.75']]]])
            ->get('/ventas/nueva')->assertOk()
            ->assertSee('<option value="UNO" selected>Un solo método</option><option value="DIVIDIDO"  disabled>Dividir entre dos métodos (requiere dos métodos activos)</option>', false)
            ->assertSee('<select name="pagos[0][medio]" data-sale-payment-method required><option value="EFECTIVO" selected>Efectivo</option></select>', false)
            ->assertSee('data-sale-payment-line="1" disabled  hidden', false)->assertSee('Desactivados en Métodos de pago: QR.');
    }

    public function test_sale_form_blocks_confirmation_when_every_payment_method_is_inactive(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types(efectivo: 'INACTIVO', qr: 'INACTIVO'));
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->get('/ventas/nueva')->assertOk()
            ->assertSee('Todos los métodos de pago están desactivados. Activa al menos uno en Métodos de pago antes de vender.')
            ->assertSee('href="'.route('ventas.metodos-pago.index').'">Revisar métodos de pago</a>', false)
            ->assertSee('data-catalog-ready="false"', false)->assertSee('data-product-submit disabled', false)->assertDontSee('data-sale-payment-inactive', false)
            ->assertSee('<select name="pagos[0][medio]" data-sale-payment-method required></select>', false);
    }

    public function test_sale_form_links_the_payment_methods_screen_when_the_catalog_is_incomplete(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')
            ->andThrow(ValidationException::withMessages(['pagos' => 'Hay métodos de pago duplicados. Revísalos en Métodos de pago antes de vender.']));
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->get('/ventas/nueva')->assertOk()
            ->assertSee('Hay métodos de pago duplicados. Revísalos en Métodos de pago antes de vender.')
            ->assertSee('Revisar métodos de pago')->assertSee('data-catalog-ready="false"', false)->assertSee('data-product-submit disabled', false)
            ->assertDontSee('data-sale-payment-inactive', false);
    }

    public function test_sales_history_links_to_payment_methods(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('listar')->andReturn(new LengthAwarePaginator(new Collection([$this->sale()]), 1, 25));

        $this->actingAs($this->account())->get('/ventas')->assertOk()->assertSee('href="'.route('ventas.metodos-pago.index').'">Métodos de pago</a>', false);
    }

    /** Con la caché de rutas anterior la pantalla de métodos de pago aún no existe: las ventas se muestran sin el enlace. */
    public function test_sales_screens_render_while_cached_routes_lack_payment_methods(): void
    {
        $router = $this->app->make('router');
        $cache = new RouteCollection;
        foreach ($router->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'ventas.metodos-pago.')) {
                $cache->add($route);
            }
        }
        $router->setRoutes($cache);
        $this->assertFalse(Route::has('ventas.metodos-pago.index'));
        $this->mock(VentaConsultaService::class)->shouldReceive('listar')->andReturn(new LengthAwarePaginator(new Collection([$this->sale()]), 1, 25));
        $this->app->make(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types(qr: 'INACTIVO'));
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->get('/ventas')->assertOk()->assertSee('Nueva venta')->assertDontSee('/ventas/metodos-pago', false);
        $this->get('/ventas/nueva')->assertOk()->assertSee('Desactivados en Métodos de pago: QR.')->assertDontSee('/ventas/metodos-pago', false);
    }

    /** Una instalación con la caché de rutas anterior no conoce la administración de clientes hasta su activación. */
    public function test_sales_screens_render_while_cached_routes_lack_client_administration(): void
    {
        $router = $this->app->make('router');
        $cache = new RouteCollection;
        foreach ($router->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'ventas.clientes.admin.')) {
                $cache->add($route);
            }
        }
        $router->setRoutes($cache);
        $this->assertFalse(Route::has('ventas.clientes.admin.index'));
        $this->mock(VentaConsultaService::class)->shouldReceive('listar')->andReturn(new LengthAwarePaginator(new Collection([$this->sale()]), 1, 25));
        $this->app->make(VentaConsultaService::class)->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $this->mock(VentaPagoService::class)->shouldReceive('catalogo')->andReturn($this->types());
        $this->mock(ClienteVentaService::class)->shouldReceive('registrados')->andReturn([]);

        $this->actingAs($this->account())->get('/ventas')->assertOk()->assertSee('Nueva venta')->assertDontSee('/ventas/clientes/administrar', false);
        $this->get('/ventas/nueva')->assertOk()->assertSee('data-sale-form', false)->assertDontSee('Registrar un cliente nuevo');
    }

    public function test_sale_detail_shows_payments_and_inventory_trace(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('detalle')->with(Mockery::type(User::class), '10')->andReturn(['venta' => $this->sale(), 'movimientos' => collect([(object) ['id_movimiento_presentacion' => 91, 'tipo' => 'VENTA', 'fecha' => '2026-11-28 12:00:00']])]);
        $this->actingAs($this->account())->get('/ventas/10')->assertOk()->assertSee('Pagos registrados')->assertSeeInOrder(['Total Bs', '7.75', 'Precio unitario Bs', '7.75', '7.75', 'Monto Bs', '7.75'])->assertDontSee('7.7500')->assertSee('Asignación por lote')->assertSee('Movimientos de inventario');
    }

    public function test_product_and_client_search_are_read_only_json_routes(): void
    {
        $this->mock(VentaConsultaService::class)->shouldReceive('presentaciones')->with('Paracetamol')->andReturn([['id' => '2', 'precio_unitario' => '0.7500']]);
        $this->mock(ClienteVentaService::class)->shouldReceive('buscar')->with('123')->andReturn([['id' => '9', 'nombre' => 'Ana', 'ci' => '123']]);
        $this->actingAs($this->account())->getJson('/ventas/presentaciones?buscar=%20Paracetamol%20')->assertOk()->assertJsonPath('data.0.precio_unitario', '0.7500');
        $this->getJson('/ventas/clientes?buscar=123')->assertOk()->assertJsonPath('data.0.nombre', 'Ana');
    }

    public function test_sale_confirmation_delegates_to_the_atomic_service(): void
    {
        $this->mock(VentaConfirmacionService::class)->shouldReceive('confirmar')->once()->with(Mockery::on(static fn (array $d): bool => $d['nro_comprobante'] === 'CAN-PRUEBA' && ! isset($d['monto_total'])), Mockery::type(User::class))->andReturn($this->sale());
        $this->actingAs($this->account())->post('/ventas', $this->data())->assertRedirect(route('ventas.show', 10));
    }

    #[TestWith(['detalles', []])]
    #[TestWith(['nro_comprobante', ' '])]
    #[TestWith(['id_cliente', '-1'])]
    #[TestWith(['detalles.0.cantidad', '0'])]
    #[TestWith(['detalles.0.cantidad', '0.5'])]
    #[TestWith(['detalles.0.cantidad', '9223372036854775808'])]
    #[TestWith(['detalles.0.precio_esperado', '0'])]
    #[TestWith(['detalles.0.precio_unitario', '0.01'])]
    #[TestWith(['detalles.0.id_lote', 99])]
    #[TestWith(['detalles.0.id_producto', 99])]
    #[TestWith(['detalles.0.subtotal', '0.01'])]
    #[TestWith(['monto_total', '0.01'])]
    #[TestWith(['estado', 'CONFIRMADA'])]
    #[TestWith(['id_usuario', 1])]
    #[TestWith(['pagos', []])]
    #[TestWith(['pagos.0.monto', '0'])]
    #[TestWith(['pagos.0.monto', '-1'])]
    #[TestWith(['pagos.0.monto', '1.00001'])]
    #[TestWith(['pagos.0.medio', ''])]
    #[TestWith(['pagos.0.medio', ['EFECTIVO']])]
    #[TestWith(['pagos', [['medio' => 'EFECTIVO', 'monto' => '1'], ['medio' => 'QR', 'monto' => '1'], ['medio' => 'TARJETA', 'monto' => '5.75']]])]
    #[TestWith(['pagos.0.id_tipo_pago', 999])]
    public function test_invalid_inputs_and_forged_amounts_are_rejected(string $field, mixed $value): void
    {
        $data = $this->data();
        data_set($data, $field, $value);
        $this->mock(VentaConfirmacionService::class)->shouldNotReceive('confirmar');
        $this->actingAs($this->account())->postJson('/ventas', $data)->assertUnprocessable();
    }

    #[TestWith(['/ventas?pagina=0'])]
    #[TestWith(['/ventas?estado=PAGADA'])]
    #[TestWith(['/ventas?desde=2026-11-28&hasta=2026-11-01'])]
    public function test_invalid_history_filters_are_rejected(string $url): void
    {
        $this->mock(VentaConsultaService::class)->shouldNotReceive('listar');
        $this->actingAs($this->account())->getJson($url)->assertUnprocessable();
    }

    public function test_confirmation_requires_real_csrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->actingAs($this->account())->post('/ventas', $this->data())->assertStatus(419);
    }

    private function data(): array
    {
        return ['nro_comprobante' => ' CAN-PRUEBA ', 'id_cliente' => null, 'detalles' => [['id_unidad_comercial' => '2', 'cantidad' => '1', 'precio_esperado' => '7.7500']],
            'pagos' => [['medio' => 'EFECTIVO', 'monto' => '7.7500', 'referencia_pago' => null]]];
    }

    /** @return list<array{id:string,nombre:string,ci:?string}> */
    private function registeredClients(): array
    {
        return [['id' => '9', 'nombre' => 'Ana Quispe', 'ci' => '4567890 LP'], ['id' => '12', 'nombre' => 'Jorge Flores', 'ci' => null]];
    }

    private function types(string $efectivo = 'ACTIVO', string $qr = 'ACTIVO', ?string $tarjeta = null): array
    {
        $types = ['EFECTIVO' => (new TipoPago)->newFromBuilder(['id_tipo_pago' => 37, 'nombre' => 'EFECTIVO', 'estado' => $efectivo]),
            'QR' => (new TipoPago)->newFromBuilder(['id_tipo_pago' => 99, 'nombre' => 'QR', 'estado' => $qr])];
        if ($tarjeta !== null) {
            $types['TARJETA'] = (new TipoPago)->newFromBuilder(['id_tipo_pago' => 120, 'nombre' => 'Tarjeta', 'estado' => $tarjeta]);
        }

        return $types;
    }

    private function sale(): Venta
    {
        $client = (new Cliente)->newFromBuilder(['id_cliente' => 9, 'nombre' => 'Cliente no registrado', 'apellido' => null, 'ci' => null]);
        $product = (new Producto)->newFromBuilder(['id_producto' => 7, 'nombre' => 'Paracetamol', 'concentracion' => '500 mg']);
        $unit = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 2, 'id_producto' => 7, 'nombre' => 'Blíster']);
        $unit->setRelation('producto', $product);
        $detail = (new DetalleVenta)->newFromBuilder(['id_detalle_venta' => 12, 'cantidad' => '1', 'precio_unitario' => '7.7500', 'subtotal' => '7.7500']);
        $detail->setRelation('unidadComercial', $unit);
        $detail->setRelation('asignacionesLote', new Collection);
        $pay = (new DetallePago)->newFromBuilder(['monto' => '7.7500', 'referencia_pago' => null, 'fecha_pago' => '2026-11-28 12:00:00']);
        $pay->setRelation('tipoPago', $this->types()['EFECTIVO']);
        $sale = (new Venta)->newFromBuilder(['id_venta' => 10, 'fecha' => '2026-11-28', 'hora' => '08:00:00', 'nro_comprobante' => 'CAN-PRUEBA', 'estado' => 'CONFIRMADA', 'monto_total' => '7.7500', 'detalles_count' => 1]);
        $sale->setRelation('cliente', $client);
        $sale->setRelation('usuario', $this->account());
        $sale->setRelation('detalles', new Collection([$detail]));
        $sale->setRelation('pagos', new Collection([$pay]));

        return $sale;
    }

    private function account(string $role = 'Administrador'): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRawAttributes(['id_usuario' => 42, 'estado' => 'ACTIVO', 'id_empleado' => 11, 'id_rol' => 2], true);
        $user->setRelation('empleado', (new Empleado)->newFromBuilder(['id_empleado' => 11, 'estado' => 'ACTIVO']));
        $user->setRelation('rol', (new Rol)->newFromBuilder(['id_rol' => 2, 'nombre' => $role, 'estado' => 'ACTIVO']));
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }
}
