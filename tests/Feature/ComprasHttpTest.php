<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\Empleado;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Rol;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Services\CompraConsultaService;
use App\Services\CompraRecepcionService;
use App\Services\CompraRegistroService;
use App\Services\InventarioConsultaService;
use App\Services\ProveedorService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\DatabasePresenceVerifierInterface;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ComprasHttpTest extends TestCase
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
        $presence = Mockery::mock(DatabasePresenceVerifierInterface::class);
        $presence->shouldReceive('setConnection')->withAnyArgs();
        $presence->shouldReceive('getCount')->andReturnUsing(static fn (string $table, string $column, mixed $value): int => $table === 'proveedor' && (($column === 'id_proveedor' && (string) $value === '9') || ($column === 'nit' && $value === 'DUPLICADO')) ? 1 : 0);
        $this->app->make('validator')->setPresenceVerifier($presence);
    }

    protected function tearDown(): void
    {
        $this->assertSame($this->maintenanceHash, is_file(storage_path('framework/down')) ? hash_file('sha256', storage_path('framework/down')) : null);
        parent::tearDown();
    }

    public static function endpoints(): iterable
    {
        foreach ([['GET', '/compras'], ['GET', '/compras/nueva'], ['GET', '/compras/presentaciones'], ['POST', '/compras'],
            ['GET', '/compras/10'], ['GET', '/compras/10/recepcion'], ['POST', '/compras/10/recepcion'],
            ['GET', '/compras/proveedores'], ['GET', '/compras/proveedores/nuevo'], ['POST', '/compras/proveedores'],
            ['GET', '/compras/proveedores/9'], ['GET', '/compras/proveedores/9/editar'], ['PATCH', '/compras/proveedores/9']] as $route) {
            yield $route;
        }
    }

    #[DataProvider('endpoints')]
    public function test_routes_require_authentication_and_administration(string $method, string $path): void
    {
        $this->json($method, $path)->assertUnauthorized();
        $this->actingAs($this->account('Vendedor'))->json($method, $path)->assertForbidden();
    }

    public function test_supplier_list_and_forms_use_only_real_fields(): void
    {
        $service = $this->mock(ProveedorService::class);
        $service->shouldReceive('listar')->with('Distribuidora', 1)->andReturn(new LengthAwarePaginator(new Collection([$this->supplier()]), 1, 25));
        $service->shouldReceive('detalle')->with('9')->andReturn($this->supplier());
        $this->actingAs($this->account())->get('/compras/proveedores?buscar=Distribuidora')->assertOk()->assertSee('Distribuidora')->assertSee('NIT');
        $this->get('/compras/proveedores/nuevo')->assertOk()->assertSee('Nuevo proveedor')->assertSee('name="nit"', false)->assertDontSee('name="estado"', false);
        $this->get('/compras/proveedores/9/editar')->assertOk()->assertSee('Editar proveedor');
        $this->get('/compras/proveedores/9')->assertOk()->assertSee('Historial de compras del proveedor');
    }

    public function test_supplier_save_normalizes_optional_blanks_without_inventing_state(): void
    {
        $this->mock(ProveedorService::class)->shouldReceive('guardar')->once()->with(Mockery::on(static fn (array $d): bool => $d['nombre'] === 'Distribuidora' && $d['nit'] === null), Mockery::type(User::class), null)->andReturn($this->supplier());
        $this->actingAs($this->account())->post('/compras/proveedores', ['nombre' => ' Distribuidora ', 'nit' => ' '])->assertRedirect(route('compras.proveedores.show', 9));
    }

    #[TestWith([['nombre' => ' ']])]
    #[TestWith([['nombre' => 'A', 'nit' => 'DUPLICADO']])]
    #[TestWith([['nombre' => 'A', 'correo' => 'incorrecto']])]
    #[TestWith([['nombre' => 'A', 'estado' => 'ACTIVO']])]
    public function test_invalid_supplier_input_is_rejected_before_persistence(array $data): void
    {
        $this->mock(ProveedorService::class)->shouldNotReceive('guardar');
        $this->actingAs($this->account())->postJson('/compras/proveedores', $data)->assertUnprocessable();
    }

    public function test_purchase_form_and_history_are_rendered(): void
    {
        $service = $this->mock(CompraConsultaService::class);
        $service->shouldReceive('proveedores')->andReturn(new Collection([$this->supplier()]));
        $service->shouldReceive('seleccionadas')->with([])->andReturn([]);
        $service->shouldReceive('listar')->once()->with(Mockery::on(static fn (array $f): bool => $f['estado'] === 'BORRADOR' && $f['hasta'] === '2026-11-28'), 1)
            ->andReturn(new LengthAwarePaginator(new Collection([$this->purchase()]), 1, 25));
        $this->actingAs($this->account())->get('/compras/nueva')->assertOk()->assertSee('data-purchase-form', false)->assertSee('Número completo')->assertSee('name="_token"', false)->assertDontSee('name="monto_total"', false);
        $this->get('/compras?estado=BORRADOR&hasta=2026-11-28')->assertOk()->assertSee('Historial de compras')->assertSee('41.3702');
    }

    public function test_detail_and_complete_receipt_show_purchased_units_and_lot_fields(): void
    {
        $this->mock(CompraConsultaService::class)->shouldReceive('detalle')->with('10')->andReturn(['compra' => $this->purchase(), 'movimiento' => null]);
        $this->mock(InventarioConsultaService::class)->shouldReceive('posiciones')->andReturn([(object) ['id_posicion' => 1, 'codigo' => 'A1', 'descripcion' => 'Estante', 'fila_codigo' => 'F1', 'estante_codigo' => 'E1', 'etiqueta' => 'Estante E1 · Fila F1 · Posición A1']]);
        $this->actingAs($this->account())->get('/compras/10')->assertOk()->assertSee('Recibir mercancía')->assertSee('41.3702');
        $this->get('/compras/10/recepcion')->assertOk()->assertSee('data-reception-form', false)->assertSee('codigo_lote')->assertSee('fecha_vencimiento')->assertSee('Confirmar recepción completa')
            ->assertSee('Estante E1 · Fila F1 · Posición A1 · Estante')->assertDontSee('No hay posiciones registradas');
    }

    public function test_purchase_uses_the_authorized_registration_service(): void
    {
        $this->mock(CompraRegistroService::class)->shouldReceive('registrar')->once()->with(Mockery::on(static fn (array $d): bool => $d['nro_documento'] === 'A-001' && ! isset($d['monto_total'])), Mockery::type(User::class))->andReturn($this->purchase());
        $this->actingAs($this->account())->post('/compras', $this->purchaseData())->assertRedirect(route('compras.show', 10));
    }

    public function test_receipt_uses_the_shared_transactional_service(): void
    {
        $this->mock(CompraRecepcionService::class)->shouldReceive('recibir')->once()->with('10', Mockery::type('array'), Mockery::type(User::class))->andReturn((object) ['id_movimiento_presentacion' => 91]);
        $this->actingAs($this->account())->post('/compras/10/recepcion', $this->receiptData())->assertRedirect(route('compras.show', 10));
    }

    #[TestWith(['fecha', '2026-02-30'])]
    #[TestWith(['id_proveedor', '999'])]
    #[TestWith(['detalles', []])]
    #[TestWith(['monto_total', '0'])]
    #[TestWith(['estado', 'CONFIRMADA'])]
    #[TestWith(['id_usuario', 1])]
    #[TestWith(['detalles.0.cantidad', '0'])]
    #[TestWith(['detalles.0.cantidad', '1.5'])]
    #[TestWith(['detalles.0.costo_unitario', '-1'])]
    #[TestWith(['detalles.0.costo_unitario', '1.12345'])]
    #[TestWith(['detalles.0.subtotal', '0'])]
    #[TestWith(['detalles.0.id_producto', 99])]
    public function test_purchase_rejects_invalid_fields_and_client_totals(string $field, mixed $value): void
    {
        $data = $this->purchaseData();
        data_set($data, $field, $value);
        $this->mock(CompraRegistroService::class)->shouldNotReceive('registrar');
        $this->actingAs($this->account())->postJson('/compras', $data)->assertUnprocessable();
    }

    #[TestWith(['detalles', []])]
    #[TestWith(['estado', 'CONFIRMADA'])]
    #[TestWith(['detalles.0.lotes.0.cantidad', '-1'])]
    #[TestWith(['detalles.0.lotes.0.cantidad', '9223372036854775808'])]
    #[TestWith(['detalles.0.lotes.0.fecha_vencimiento', '2027-02-30'])]
    #[TestWith(['detalles.0.lotes.0.cantidad_disponible', '10'])]
    #[TestWith(['detalles.0.lotes.0.id_producto', 99])]
    public function test_receipt_rejects_forged_relationships_and_balances(string $field, mixed $value): void
    {
        $data = $this->receiptData();
        data_set($data, $field, $value);
        $this->mock(CompraRecepcionService::class)->shouldNotReceive('recibir');
        $this->actingAs($this->account())->postJson('/compras/10/recepcion', $data)->assertUnprocessable();
    }

    #[TestWith(['POST', '/compras'])]
    #[TestWith(['POST', '/compras/10/recepcion'])]
    #[TestWith(['POST', '/compras/proveedores'])]
    #[TestWith(['PATCH', '/compras/proveedores/9'])]
    public function test_all_writes_require_csrf(string $method, string $path): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->actingAs($this->account())->call($method, $path)->assertStatus(419);
    }

    private function supplier(): Proveedor
    {
        return (new Proveedor)->newFromBuilder(['id_proveedor' => 9, 'nombre' => 'Distribuidora', 'nit' => '123456', 'razon_social' => 'Distribuidora SRL',
            'telefono' => null, 'correo' => null, 'direccion' => null, 'compras_count' => 1]);
    }

    private function purchase(): Compra
    {
        $p = (new Producto)->newFromBuilder(['id_producto' => 7, 'nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'requiere_vencimiento' => 1]);
        $u = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => 2, 'id_producto' => 7, 'nombre' => 'Caja', 'factor_conversion_base' => '100']);
        $u->setRelation('producto', $p);
        $d = (new DetalleCompra)->newFromBuilder(['id_detalle_compra' => 12, 'id_compra' => 10, 'id_unidad_comercial' => 2,
            'cantidad' => '3', 'costo_unitario' => '13.7900', 'subtotal' => '41.3700']);
        $d->setRelation('unidadComercial', $u);
        $d->setRelation('lotes', new Collection);
        $c = (new Compra)->newFromBuilder(['id_compra' => 10, 'fecha' => '2026-11-28', 'nro_documento' => 'A-001', 'monto_total' => '41.3702',
            'estado' => 'BORRADOR', 'id_usuario' => 42, 'id_proveedor' => 9, 'detalles_count' => 1]);
        $c->setRelation('proveedor', $this->supplier());
        $c->setRelation('usuario', $this->account());
        $c->setRelation('detalles', new Collection([$d]));

        return $c;
    }

    private function purchaseData(): array
    {
        return ['fecha' => '2026-11-28', 'id_proveedor' => '9', 'nro_documento' => ' A-001 ',
            'detalles' => [['id_unidad_comercial' => '2', 'cantidad' => '3', 'costo_unitario' => '10.1234']]];
    }

    private function receiptData(): array
    {
        return ['detalles' => [['id_detalle_compra' => '12', 'lotes' => [['codigo_lote' => 'ABC', 'cantidad' => '3', 'fecha_fabricacion' => null,
            'fecha_vencimiento' => '2027-12-31', 'id_posicion' => '1']]]]];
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
