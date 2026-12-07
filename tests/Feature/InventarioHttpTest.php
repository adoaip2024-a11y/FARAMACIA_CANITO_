<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empleado;
use App\Models\Estante;
use App\Models\ExistenciaPresentacion;
use App\Models\Fila;
use App\Models\Lote;
use App\Models\Posicion;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Services\CatalogoAuxiliarService;
use App\Services\InventarioConsultaService;
use App\Services\InventarioMatrizService;
use App\Services\InventarioMovimientoService;
use App\Services\LoteRegistroService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\DatabasePresenceVerifierInterface;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InventarioHttpTest extends TestCase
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
            DB::extend($name, static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
                static fn () => throw new LogicException('No se permite abrir PDO en las pruebas HTTP offline.'),
                ':memory:', '', ['name' => $name, 'driver' => 'mysql'],
            ));
        }
        $presence = Mockery::mock(DatabasePresenceVerifierInterface::class);
        $presence->shouldReceive('setConnection')->withAnyArgs();
        $presence->shouldReceive('getCount')->andReturnUsing(static function (string $table, string $column, mixed $value, mixed $except = null, mixed $id = null, array $extra = []): int {
            return (string) ($extra['id_producto'] ?? '') === '7'
                && (($table === 'unidad_comercial' && in_array((string) $value, ['1', '2'], true))
                    || ($table === 'lote' && (string) $value === '11')) ? 1 : 0;
        });
        $this->app->make('validator')->setPresenceVerifier($presence);
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->maintenanceHash, is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null);
        parent::tearDown();
    }

    public static function endpoints(): iterable
    {
        yield ['GET', '/inventario'];
        yield ['GET', '/inventario/productos/7'];
        yield ['GET', '/inventario/productos/7/lotes/11'];
        yield ['GET', '/inventario/productos/7/lotes/nuevo'];
        yield ['GET', '/inventario/movimientos'];
        yield ['GET', '/inventario/movimientos/91'];
        yield ['POST', '/inventario/productos/7/lotes'];
        yield ['POST', '/inventario/productos/7/matriz'];
        yield ['POST', '/inventario/productos/7/ajustes'];
        yield ['POST', '/inventario/productos/7/salidas-fifo'];
        yield ['POST', '/inventario/productos/7/aperturas'];
        yield ['POST', '/inventario/productos/7/lotes/11/bloqueo'];
        yield ['POST', '/inventario/productos/7/lotes/11/desbloqueo'];
    }

    #[DataProvider('endpoints')]
    public function test_all_inventory_routes_require_authentication(string $method, string $url): void
    {
        $this->call($method, $url)->assertRedirect(route('login'));
        $this->json($method, $url)->assertUnauthorized();
    }

    #[DataProvider('endpoints')]
    public function test_all_inventory_routes_require_an_administrator(string $method, string $url): void
    {
        $this->actingAs($this->account('Vendedor'))->call($method, $url)->assertForbidden();
    }

    public function test_inventory_search_passes_valid_filters_and_renders_physical_presentations(): void
    {
        $product = $this->product();
        $summary = $this->app->make(InventarioConsultaService::class)->resumen($product);
        $this->mock(InventarioConsultaService::class)->shouldReceive('listar')->once()->with(Mockery::on(static fn (array $f): bool => $f['buscar'] === 'Paracetamol' && $f['solo_con_stock'] === '1' && $f['vencimiento'] === 'proximos'), 25, 1)
            ->andReturn(new LengthAwarePaginator(new Collection([$product]), 1, 25, 1));
        $this->app->make(InventarioConsultaService::class)->shouldReceive('resumen')->with($product)->andReturn($summary);
        $this->mock(CatalogoAuxiliarService::class)->shouldReceive('filtrosProductos')->andReturn([
            'categorias' => new Collection([(new Categoria)->newFromBuilder(['id_categoria' => 1, 'nombre' => 'Analgésicos'])]), 'formas' => new Collection,
        ]);
        $this->actingAs($this->account())->get('/inventario?buscar=%20Paracetamol%20&vencimiento=proximos')->assertOk()
            ->assertSee('Inventario')->assertSee('Paracetamol')->assertSee('Existencia física en base')->assertSee('Cuadrado')->assertSee('Ver lotes');
    }

    #[TestWith(['/inventario?pagina=0'])]
    #[TestWith(['/inventario?vencimiento=otro'])]
    #[TestWith(['/inventario?estado_lote=AGOTADO'])]
    #[TestWith(['/inventario?solo_con_stock=2'])]
    #[TestWith(['/inventario/movimientos?tipo=AJUSTE'])]
    #[TestWith(['/inventario/movimientos?desde=2026-11-30&hasta=2026-11-01'])]
    public function test_invalid_filters_are_rejected_before_queries(string $url): void
    {
        $this->mock(InventarioConsultaService::class)->shouldNotReceive('listar', 'movimientos');
        $this->actingAs($this->account())->getJson($url)->assertUnprocessable();
    }

    public function test_product_inventory_and_fifo_form_are_rendered_with_csrf(): void
    {
        $product = $this->product();
        $summary = $this->app->make(InventarioConsultaService::class)->resumen($product);
        $this->mock(InventarioConsultaService::class)->shouldReceive('producto')->with('7')->andReturn($product);
        $this->app->make(InventarioConsultaService::class)->shouldReceive('resumen')->with($product)->andReturn($summary);
        $this->actingAs($this->account())->get('/inventario/productos/7')->assertOk()->assertSee('Lotes en orden de ingreso FIFO')
            ->assertSee('Registrar inventario inicial')->assertSee('Documentar salida FIFO')->assertSee('name="_token"', false)
            ->assertSee('name="clave_operacion"', false)->assertDontSee('name="cantidad_disponible"', false)
            ->assertSeeInOrder(['<th>Vencimiento</th><th>Ubicación</th>', 'L11', '31/12/2027', 'Estante E1 · Fila F1 · Posición A1', 'ACTIVO'], false);
    }

    public function test_initial_lot_form_counts_each_presentation_without_fictitious_purchases(): void
    {
        $this->mock(InventarioConsultaService::class)->shouldReceive('producto')->with('7')->andReturn($this->product());
        $this->app->make(InventarioConsultaService::class)->shouldReceive('posiciones')->andReturn([(object) ['id_posicion' => 4, 'codigo' => 'P4', 'descripcion' => 'Estante A', 'fila_codigo' => 'F1', 'estante_codigo' => 'E1', 'etiqueta' => 'Estante E1 · Fila F1 · Posición P4']]);
        $this->actingAs($this->account())->get('/inventario/productos/7/lotes/nuevo')->assertOk()
            ->assertSee('sin crear compras ficticias')->assertSee('name="presentaciones[0][id_unidad_comercial]"', false)
            ->assertSee('name="presentaciones[1][cantidad]"', false)->assertSee('Registrar lote y existencias')
            ->assertDontSee('name="id_detalle_compra"', false)->assertDontSee('name="cantidad_inicial"', false)
            ->assertSee('Estante E1 · Fila F1 · Posición P4 · Estante A')->assertDontSee('No hay posiciones registradas.');
    }

    public function test_initial_lot_form_links_to_locations_when_no_position_exists(): void
    {
        $this->mock(InventarioConsultaService::class)->shouldReceive('producto')->with('7')->andReturn($this->product());
        $this->app->make(InventarioConsultaService::class)->shouldReceive('posiciones')->andReturn([]);
        $this->actingAs($this->account())->get('/inventario/productos/7/lotes/nuevo')->assertOk()
            ->assertSee('No hay posiciones registradas.')->assertSee('href="'.route('inventario.ubicaciones.index').'"', false);
    }

    /** Una instalación con la caché de rutas anterior no conoce Ubicaciones hasta su activación. */
    public function test_inventory_screens_render_while_cached_routes_lack_locations(): void
    {
        $router = $this->app->make('router');
        $cache = new RouteCollection;
        foreach ($router->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'inventario.ubicaciones.')) {
                $cache->add($route);
            }
        }
        $router->setRoutes($cache);
        $this->assertFalse(Route::has('inventario.ubicaciones.index'));

        $product = $this->product();
        $summary = $this->app->make(InventarioConsultaService::class)->resumen($product);
        $this->mock(InventarioConsultaService::class)->shouldReceive('listar')->andReturn(new LengthAwarePaginator(new Collection([$product]), 1, 25, 1));
        $this->app->make(InventarioConsultaService::class)->shouldReceive('resumen')->with($product)->andReturn($summary);
        $this->app->make(InventarioConsultaService::class)->shouldReceive('producto')->with('7')->andReturn($product);
        $this->app->make(InventarioConsultaService::class)->shouldReceive('posiciones')->andReturn([]);
        $this->mock(CatalogoAuxiliarService::class)->shouldReceive('filtrosProductos')->andReturn(['categorias' => new Collection, 'formas' => new Collection]);

        $this->actingAs($this->account())->get('/inventario')->assertOk()->assertSee('Historial de movimientos')->assertDontSee('/inventario/ubicaciones', false);
        $this->get('/inventario/productos/7/lotes/nuevo')->assertOk()->assertSee('No hay posiciones registradas.')->assertDontSee('/inventario/ubicaciones', false);
    }

    public function test_lot_view_shows_balances_and_separate_adjustment_and_opening_forms(): void
    {
        $product = $this->product();
        $summary = $this->app->make(InventarioConsultaService::class)->resumen($product);
        $this->mock(InventarioConsultaService::class)->shouldReceive('lote')->with('7', '11')->andReturn(['producto' => $product, 'lote' => $product->lotes->first(), 'resumen' => $summary]);
        $this->actingAs($this->account())->get('/inventario/productos/7/lotes/11')->assertOk()
            ->assertSee('Ajuste autorizado')->assertSee('Apertura de presentación')->assertSee('Entrada por ajuste')
            ->assertSee('Salida por ajuste')->assertSee('Cantidad inicial en base')->assertSee('30')
            ->assertSeeInOrder(['<dt>Ubicación</dt><dd>Estante E1 · Fila F1 · Posición A1</dd>', '<dt>Fecha de fabricación</dt><dd>01/10/2026</dd>'], false);
    }

    public function test_history_and_signed_movement_details_are_readable(): void
    {
        $movement = (object) ['id_movimiento_presentacion' => 91, 'fecha' => '2026-11-28 12:00:00', 'tipo' => 'EGRESO',
            'usuario_login' => 'admin', 'id_ingreso' => null, 'id_egreso' => 3, 'id_compra' => null, 'id_venta' => null,
            'clave_operacion' => 'INV-91', 'observacion' => 'Salida autorizada'];
        $this->mock(InventarioConsultaService::class)->shouldReceive('movimientos')->andReturn(new LengthAwarePaginator([$movement], 1, 25));
        $this->actingAs($this->account())->get('/inventario/movimientos')->assertOk()->assertSee('EGRESO')->assertSee('Ver trazabilidad');
        $this->app->make(InventarioConsultaService::class)->shouldReceive('movimiento')->with('91')->andReturn([
            'movimiento' => $movement, 'detalles' => [(object) ['id_detalle_movimiento_presentacion' => 5, 'id_producto' => 7, 'id_lote' => 11,
                'producto_nombre' => 'Paracetamol', 'codigo_lote' => 'L11', 'presentacion_nombre' => 'Caja', 'cantidad' => '-2']],
            'equivalencias' => [5 => '-20'],
        ]);
        $this->actingAs($this->account())->get('/inventario/movimientos/91')->assertOk()->assertSee('Cantidad física con signo')->assertSee('-20');
    }

    public function test_initial_inventory_delegates_only_approved_fields(): void
    {
        $data = $this->lotData();
        $this->mock(LoteRegistroService::class)->shouldReceive('registrar')->once()->with('7', $data, Mockery::type(User::class))
            ->andReturn((object) ['id_movimiento_presentacion' => 91]);
        $this->actingAs($this->account())->post('/inventario/productos/7/lotes', $data)->assertRedirect(route('inventario.movimientos.show', 91))->assertSessionHas('status');
    }

    #[TestWith(['ajustes', 'ajuste'])]
    #[TestWith(['salidas-fifo', 'salidaFifo'])]
    #[TestWith(['aperturas', 'apertura'])]
    public function test_inventory_operations_delegate_validated_data(string $path, string $method): void
    {
        $data = $this->movementData();
        if ($method === 'ajuste') {
            $data['operacion'] = 'ENTRADA';
        }
        if ($method === 'salidaFifo') {
            unset($data['id_lote']);
        }
        $this->mock(InventarioMovimientoService::class)->shouldReceive($method)->once()->with('7', $data, Mockery::type(User::class))
            ->andReturn((object) ['id_movimiento_presentacion' => 91]);
        $this->actingAs($this->account())->post('/inventario/productos/7/'.$path, $data)->assertRedirect(route('inventario.movimientos.show', 91));
    }

    #[TestWith(['cantidad', '-1'])]
    #[TestWith(['cantidad', '1.5'])]
    #[TestWith(['cantidad', '0'])]
    #[TestWith(['cantidad', '9223372036854775808'])]
    #[TestWith(['id_lote', '99'])]
    #[TestWith(['id_unidad_comercial', '99'])]
    #[TestWith(['motivo', ' '])]
    #[TestWith(['id_usuario', 1])]
    #[TestWith(['cantidad_disponible', 999])]
    public function test_invalid_or_foreign_inventory_changes_are_rejected(string $field, mixed $value): void
    {
        $data = $this->movementData() + ['operacion' => 'SALIDA'];
        $data[$field] = $value;
        $this->mock(InventarioMovimientoService::class)->shouldNotReceive('ajuste');
        $this->actingAs($this->account())->postJson('/inventario/productos/7/ajustes', $data)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_initial_inventory_does_not_accept_client_balances_or_purchase_origin(): void
    {
        $data = $this->lotData() + ['cantidad_disponible' => 999, 'id_detalle_compra' => 1, 'estado' => 'ACTIVO'];
        $this->mock(LoteRegistroService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/inventario/productos/7/lotes', $data)->assertUnprocessable()
            ->assertJsonValidationErrors(['cantidad_disponible', 'id_detalle_compra', 'estado']);
    }

    public function test_matrix_initialization_reports_only_new_zero_rows(): void
    {
        $this->mock(InventarioMatrizService::class)->shouldReceive('inicializar')->once()->with('7', Mockery::type(User::class))->andReturn(2);
        $this->actingAs($this->account())->post('/inventario/productos/7/matriz')->assertRedirect(route('inventario.productos.show', 7))
            ->assertSessionHas('status', 'Matriz verificada. Registros nuevos en cero: 2. Los saldos anteriores se conservan.');
    }

    #[TestWith(['/inventario/productos/7/lotes'])]
    #[TestWith(['/inventario/productos/7/ajustes'])]
    #[TestWith(['/inventario/productos/7/salidas-fifo'])]
    #[TestWith(['/inventario/productos/7/aperturas'])]
    #[TestWith(['/inventario/productos/7/matriz'])]
    #[TestWith(['/inventario/productos/7/lotes/11/bloqueo'])]
    #[TestWith(['/inventario/productos/7/lotes/11/desbloqueo'])]
    public function test_every_write_endpoint_rejects_missing_csrf(string $path): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->actingAs($this->account())->post($path, [])->assertStatus(419);
    }

    private function lotData(): array
    {
        return ['clave_operacion' => 'TEST-F6-INI', 'codigo_lote' => 'L-NUEVO', 'fecha_fabricacion' => null,
            'fecha_vencimiento' => '2027-12-31', 'id_posicion' => '4', 'observacion' => null,
            'presentaciones' => [['id_unidad_comercial' => '2', 'cantidad' => '3']]];
    }

    private function movementData(): array
    {
        return ['clave_operacion' => 'TEST-F6-MOV', 'id_lote' => '11', 'id_unidad_comercial' => '2',
            'cantidad' => '2', 'motivo' => 'Conteo autorizado', 'observacion' => null];
    }

    private function product(): Producto
    {
        $p = (new Producto)->newFromBuilder(['id_producto' => 7, 'nombre' => 'Paracetamol', 'concentracion' => '500 mg',
            'estado' => 'ACTIVO', 'requiere_vencimiento' => 1]);
        $base = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 1, 'id_producto' => 7, 'nombre' => 'Tableta',
            'es_unidad_base' => 1, 'factor_conversion_base' => '1', 'estado' => 'ACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0]);
        $caja = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 2, 'id_producto' => 7, 'nombre' => 'Caja',
            'es_unidad_base' => 0, 'factor_conversion_base' => '10', 'estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0]);
        $lote = (new Lote)->newFromBuilder(['id_lote' => 11, 'id_producto' => 7, 'codigo_lote' => 'L11', 'estado' => 'ACTIVO',
            'cantidad_inicial' => '30', 'cantidad_disponible' => '30', 'fecha_vencimiento' => '2027-12-31',
            'fecha_ingreso_fifo' => '2026-11-01 12:00:00', 'id_detalle_compra' => null, 'id_posicion' => 4, 'fecha_fabricacion' => '2026-10-01']);
        $estante = (new Estante)->newFromBuilder(['id_estante' => 1, 'codigo' => 'E1']);
        $fila = (new Fila)->newFromBuilder(['id_fila' => 2, 'codigo' => 'F1', 'id_estante' => 1]);
        $fila->setRelation('estante', $estante);
        $posicion = (new Posicion)->newFromBuilder(['id_posicion' => 4, 'codigo' => 'A1', 'id_fila' => 2]);
        $posicion->setRelation('fila', $fila);
        $lote->setRelation('posicion', $posicion);
        $lote->setRelation('existenciasPresentacion', new Collection([(new ExistenciaPresentacion)->newFromBuilder([
            'id_existencia_presentacion' => 3, 'id_lote' => 11, 'id_producto' => 7, 'id_unidad_comercial' => 2, 'cantidad' => '3',
        ])]));
        $p->setRelation('unidadBase', $base);
        $p->setRelation('unidadesComerciales', new Collection([$base, $caja]));
        $p->setRelation('lotes', new Collection([$lote]));

        return $p;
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
