<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\DetalleCompra;
use App\Models\Empleado;
use App\Models\Rol;
use App\Models\User;
use App\Services\CompraRegistroService;
use App\Services\PoliticaPresentacionService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mockery;
use Tests\TestCase;

/** Corrección y eliminación de compras en BORRADOR, con las mismas reglas del registro y sin tocar inventario. */
class CompraBorradorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Las compras en borrador se prueban exclusivamente en SQLite en memoria.');
        }
        $connection->getPdo()->exec('PRAGMA foreign_keys = ON');

        $schema = $connection->getSchemaBuilder();
        $schema->create('proveedor', static function (Blueprint $table): void {
            $table->id('id_proveedor');
            $table->string('nombre');
            $table->string('razon_social')->nullable();
            $table->string('nit')->nullable();
            $table->string('telefono')->nullable();
            $table->string('correo')->nullable();
            $table->string('direccion')->nullable();
        });
        $schema->create('producto', static function (Blueprint $table): void {
            $table->id('id_producto');
            $table->string('nombre');
            $table->string('concentracion');
            $table->string('estado');
            $table->boolean('requiere_vencimiento');
            $table->unsignedBigInteger('id_forma_farmaceutica');
        });
        $schema->create('unidad_comercial', static function (Blueprint $table): void {
            $table->id('id_unidad_comercial');
            $table->foreignId('id_producto')->constrained('producto', 'id_producto');
            $table->string('nombre');
            $table->string('cod_barra')->nullable();
            $table->string('estado');
            $table->boolean('es_unidad_base');
            $table->unsignedBigInteger('factor_conversion_base');
            $table->unsignedBigInteger('id_unidad_fraccionamiento')->nullable();
            $table->boolean('habilitada_compra');
            $table->boolean('habilitada_venta');
        });
        $schema->create('compra', static function (Blueprint $table): void {
            $table->id('id_compra');
            $table->date('fecha');
            $table->string('estado');
            $table->decimal('monto_total', 18, 4);
            $table->string('nro_documento');
            $table->unsignedBigInteger('id_usuario');
            $table->foreignId('id_proveedor')->constrained('proveedor', 'id_proveedor')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(['id_proveedor', 'nro_documento'], 'uq_compra_documento');
        });
        $schema->create('detalle_compra', static function (Blueprint $table): void {
            $table->id('id_detalle_compra');
            $table->unsignedBigInteger('cantidad');
            $table->decimal('costo_unitario', 18, 4);
            $table->decimal('subtotal', 18, 4);
            $table->foreignId('id_compra')->constrained('compra', 'id_compra')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('id_unidad_comercial')->constrained('unidad_comercial', 'id_unidad_comercial')->restrictOnDelete()->restrictOnUpdate();
        });
        $schema->create('lote', static function (Blueprint $table): void {
            $table->id('id_lote');
            $table->string('codigo_lote');
            $table->foreignId('id_detalle_compra')->nullable()->constrained('detalle_compra', 'id_detalle_compra')->restrictOnDelete()->restrictOnUpdate();
            $table->unsignedBigInteger('id_producto');
        });
        $schema->create('movimiento_presentacion', static function (Blueprint $table): void {
            $table->id('id_movimiento_presentacion');
            $table->string('tipo');
            $table->foreignId('id_compra')->nullable()->constrained('compra', 'id_compra')->restrictOnDelete()->restrictOnUpdate();
        });

        DB::table('proveedor')->insert([['nombre' => 'Distribuidora Andina'], ['nombre' => 'Droguería del Sur']]);
        DB::table('producto')->insert(['nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'estado' => 'ACTIVO', 'requiere_vencimiento' => true, 'id_forma_farmaceutica' => 1]);
        DB::table('unidad_comercial')->insert([
            ['id_producto' => 1, 'nombre' => 'Tableta', 'estado' => 'ACTIVO', 'es_unidad_base' => true, 'factor_conversion_base' => 1, 'id_unidad_fraccionamiento' => null, 'habilitada_compra' => true, 'habilitada_venta' => true],
            ['id_producto' => 1, 'nombre' => 'Caja x100', 'estado' => 'ACTIVO', 'es_unidad_base' => false, 'factor_conversion_base' => 100, 'id_unidad_fraccionamiento' => 1, 'habilitada_compra' => true, 'habilitada_venta' => false],
            ['id_producto' => 1, 'nombre' => 'Blíster x10', 'estado' => 'INACTIVO', 'es_unidad_base' => false, 'factor_conversion_base' => 10, 'id_unidad_fraccionamiento' => 1, 'habilitada_compra' => false, 'habilitada_venta' => false],
        ]);
        $this->mock(PoliticaPresentacionService::class)->shouldReceive('clasificacion')
            ->andReturn(['version' => '1.0.0', 'tipo_envase_primario' => 'tableta', 'operaciones' => ['compra'], 'permite_fraccionamiento' => true]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    public function test_a_draft_is_corrected_with_the_registration_rules_and_stays_a_draft(): void
    {
        $compra = $this->registrar();
        $this->assertSame(['BORRADOR', '41.3700', '1'], [$compra->refresh()->estado, (string) $compra->monto_total, (string) $compra->id_usuario]);

        $this->servicio()->actualizar($compra->getKey(), ['fecha' => '2026-12-02', 'id_proveedor' => '2', 'nro_documento' => '  F-0001-0042 ',
            'detalles' => [['id_unidad_comercial' => '2', 'cantidad' => '2', 'costo_unitario' => '10'], ['id_unidad_comercial' => '1', 'cantidad' => '50', 'costo_unitario' => '0.15']]], $this->cuenta(7));

        $compra->refresh();
        $this->assertSame(['2026-12-02', '2', 'F-0001-0042', 'BORRADOR', '27.5000', '1'],
            [$compra->fecha->toDateString(), (string) $compra->id_proveedor, $compra->nro_documento, $compra->estado, (string) $compra->monto_total, (string) $compra->id_usuario]);
        $this->assertSame([['2', '2', '10.0000', '20.0000'], ['1', '50', '0.1500', '7.5000']], DetalleCompra::query()->orderBy('id_detalle_compra')->get()
            ->map(static fn (DetalleCompra $d): array => [(string) $d->id_unidad_comercial, (string) $d->cantidad, (string) $d->costo_unitario, (string) $d->subtotal])->all());
        $this->assertDatabaseMissing('detalle_compra', ['id_detalle_compra' => 1]);
        $this->assertDatabaseCount('compra', 1);
        $this->assertDatabaseCount('lote', 0);
        $this->assertDatabaseCount('movimiento_presentacion', 0);
    }

    public function test_invalid_corrections_leave_the_draft_untouched(): void
    {
        $compra = $this->registrar();
        $antes = $this->instantanea();

        foreach ([
            'detalles.0.id_unidad_comercial' => [['id_unidad_comercial' => '99', 'cantidad' => '1', 'costo_unitario' => '1']],
            'presentacion' => [['id_unidad_comercial' => '1', 'cantidad' => '1', 'costo_unitario' => '1'], ['id_unidad_comercial' => '3', 'cantidad' => '1', 'costo_unitario' => '1']],
            'detalles' => [],
        ] as $campo => $detalles) {
            $this->rechazar(fn () => $this->servicio()->actualizar($compra->getKey(), ['fecha' => '2026-12-09', 'id_proveedor' => '2', 'nro_documento' => 'X-1', 'detalles' => $detalles], $this->cuenta()), $campo);
        }
        $this->rechazar(fn () => $this->servicio()->actualizar($compra->getKey(), ['fecha' => '2026-12-09', 'id_proveedor' => '9', 'nro_documento' => 'X-1',
            'detalles' => [['id_unidad_comercial' => '1', 'cantidad' => '1', 'costo_unitario' => '1']]], $this->cuenta()), 'id_proveedor');

        $this->assertSame($antes, $this->instantanea());
    }

    public function test_the_document_number_stays_unique_per_supplier_when_correcting(): void
    {
        $this->registrar('A-001');
        $segunda = $this->registrar('B-002');
        $antes = $this->instantanea();

        $this->rechazar(fn () => $this->servicio()->actualizar($segunda->getKey(), $this->datos('A-001'), $this->cuenta()), 'nro_documento', 'Ya existe este documento completo para el proveedor seleccionado.');
        $this->assertSame($antes, $this->instantanea());

        $this->servicio()->actualizar($segunda->getKey(), ['id_proveedor' => '2'] + $this->datos('A-001'), $this->cuenta());
        $this->assertSame(['2', 'A-001'], [(string) $segunda->refresh()->id_proveedor, $segunda->nro_documento]);
    }

    public function test_deleting_a_draft_removes_its_details_and_frees_the_document_number(): void
    {
        $compra = $this->registrar('A-001');
        $otra = $this->registrar('B-002');

        $this->servicio()->eliminar($compra->getKey(), $this->cuenta());

        $this->assertDatabaseMissing('compra', ['id_compra' => $compra->getKey()]);
        $this->assertSame([(string) $otra->getKey()], DetalleCompra::query()->pluck('id_compra')->map(static fn (mixed $id): string => (string) $id)->all());
        $nueva = $this->registrar('A-001');
        $this->assertSame(['A-001', 'BORRADOR'], [$nueva->nro_documento, $nueva->estado]);
    }

    public function test_received_purchases_and_drafts_with_inventory_traces_are_never_edited_or_deleted(): void
    {
        $confirmada = $this->registrar('A-001');
        DB::table('compra')->where('id_compra', $confirmada->getKey())->update(['estado' => 'CONFIRMADA']);
        $conLote = $this->registrar('B-002');
        DB::table('lote')->insert(['codigo_lote' => 'L-1', 'id_detalle_compra' => DetalleCompra::query()->where('id_compra', $conLote->getKey())->value('id_detalle_compra'), 'id_producto' => 1]);
        $conMovimiento = $this->registrar('C-003');
        DB::table('movimiento_presentacion')->insert(['tipo' => 'COMPRA', 'id_compra' => $conMovimiento->getKey()]);
        $antes = $this->instantanea();

        foreach ([[$confirmada, 'Solo se puede editar una compra en BORRADOR. Esta compra está CONFIRMADA.', 'Solo se puede eliminar una compra en BORRADOR. Esta compra está CONFIRMADA.'],
            [$conLote, 'Esta compra ya tiene lotes o movimientos de inventario. No se puede editar.', 'Esta compra ya tiene lotes o movimientos de inventario. No se puede eliminar.'],
            [$conMovimiento, 'Esta compra ya tiene lotes o movimientos de inventario. No se puede editar.', 'Esta compra ya tiene lotes o movimientos de inventario. No se puede eliminar.']] as [$compra, $alEditar, $alEliminar]) {
            $this->rechazar(fn () => $this->servicio()->actualizar($compra->getKey(), $this->datos('Z-9'), $this->cuenta()), 'compra', $alEditar);
            $this->rechazar(fn () => $this->servicio()->eliminar($compra->getKey(), $this->cuenta()), 'compra', $alEliminar);
        }

        $this->assertSame($antes, $this->instantanea());
    }

    public function test_only_active_administrators_correct_or_delete_drafts(): void
    {
        $compra = $this->registrar();
        $antes = $this->instantanea();

        foreach ([$this->cuenta(1, 'Vendedor'), $this->cuenta(1, 'Administrador', 'INACTIVO')] as $actor) {
            foreach ([fn () => $this->servicio()->actualizar($compra->getKey(), $this->datos('Z-9'), $actor), fn () => $this->servicio()->eliminar($compra->getKey(), $actor)] as $operacion) {
                try {
                    $operacion();
                    $this->fail('Se esperaba AuthorizationException.');
                } catch (AuthorizationException) {
                }
            }
        }

        $this->assertSame($antes, $this->instantanea());
    }

    public function test_the_routes_correct_and_delete_a_draft(): void
    {
        $compra = $this->registrar('A-001');
        $this->actingAs($this->cuenta());

        $this->patch('/compras/'.$compra->getKey(), $this->datos('A-001-CORREGIDO'))->assertRedirect(route('compras.show', $compra->getKey()))
            ->assertSessionHas('status', 'Compra actualizada. Sigue en BORRADOR hasta que confirmes la recepción.');
        $this->assertSame('A-001-CORREGIDO', $compra->refresh()->nro_documento);
        $this->patchJson('/compras/'.$compra->getKey(), ['monto_total' => '1'] + $this->datos('X'))->assertUnprocessable()->assertJsonValidationErrors('monto_total');

        $this->from('/compras/'.$compra->getKey())->delete('/compras/'.$compra->getKey())->assertRedirect(route('compras.index'))
            ->assertSessionHas('status', 'Compra en borrador eliminada. Su número de documento quedó libre para registrarlo de nuevo.');
        $this->assertDatabaseCount('compra', 0);
        $this->assertDatabaseCount('detalle_compra', 0);
        $this->delete('/compras/'.$compra->getKey())->assertNotFound();
    }

    private function registrar(string $documento = 'A-001'): Compra
    {
        return $this->servicio()->registrar($this->datos($documento), $this->cuenta());
    }

    /** @return array{fecha:string,id_proveedor:string,nro_documento:string,detalles:list<array<string,string>>} */
    private function datos(string $documento): array
    {
        return ['fecha' => '2026-12-01', 'id_proveedor' => '1', 'nro_documento' => $documento,
            'detalles' => [['id_unidad_comercial' => '2', 'cantidad' => '3', 'costo_unitario' => '13.79']]];
    }

    private function servicio(): CompraRegistroService
    {
        return $this->app->make(CompraRegistroService::class);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function instantanea(): array
    {
        return ['compra' => DB::table('compra')->orderBy('id_compra')->get()->map(static fn (object $f): array => (array) $f)->all(),
            'detalle_compra' => DB::table('detalle_compra')->orderBy('id_detalle_compra')->get()->map(static fn (object $f): array => (array) $f)->all()];
    }

    private function rechazar(Closure $operacion, string $campo, ?string $mensaje = null): void
    {
        try {
            $operacion();
            $this->fail('Se esperaba un error de validación en '.$campo.'.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($campo, $error->errors());
            if ($mensaje !== null) {
                $this->assertSame([$mensaje], $error->errors()[$campo]);
            }
        }
    }

    private function cuenta(int $id = 1, string $rol = 'Administrador', string $estado = 'ACTIVO'): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->setRawAttributes(User::factory()->make(['id_usuario' => $id, 'id_rol' => 2, 'id_empleado' => 3])->getAttributes(), true);
        $user->setRelation('empleado', Empleado::factory()->make(['id_empleado' => 3, 'estado' => $estado]));
        $user->setRelation('rol', Rol::factory()->make(['id_rol' => 2, 'nombre' => $rol, 'estado' => 'ACTIVO']));
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }
}
