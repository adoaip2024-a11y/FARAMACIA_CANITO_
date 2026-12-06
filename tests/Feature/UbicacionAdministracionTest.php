<?php

namespace Tests\Feature;

use App\Models\Empleado;
use App\Models\Estante;
use App\Models\Fila;
use App\Models\Posicion;
use App\Models\Rol;
use App\Models\User;
use App\Services\InventarioConsultaService;
use App\Services\UbicacionAdministracionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\ArrayMaintenanceMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class UbicacionAdministracionTest extends TestCase
{
    private const BASE = '/inventario/ubicaciones';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(MaintenanceMode::class, new ArrayMaintenanceMode);
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Las ubicaciones se prueban exclusivamente en SQLite en memoria.');
        }
        $connection->getPdo()->exec('PRAGMA foreign_keys = ON');

        $schema = $connection->getSchemaBuilder();
        $schema->create('estante', static function (Blueprint $table): void {
            $table->id('id_estante');
            $table->string('codigo')->unique('uq_est_codigo');
            $table->text('descripcion')->nullable();
            $table->string('ubicacion');
        });
        $schema->create('fila', static function (Blueprint $table): void {
            $table->id('id_fila');
            $table->string('codigo');
            $table->text('descripcion')->nullable();
            $table->foreignId('id_estante')->constrained('estante', 'id_estante')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(['id_estante', 'codigo'], 'uq_fila_codigo');
        });
        $schema->create('posicion', static function (Blueprint $table): void {
            $table->id('id_posicion');
            $table->string('codigo');
            $table->text('descripcion')->nullable();
            $table->foreignId('id_fila')->constrained('fila', 'id_fila')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(['id_fila', 'codigo'], 'uq_pos_codigo');
        });
        $schema->create('producto', static function (Blueprint $table): void {
            $table->id('id_producto');
            $table->string('nombre');
            $table->string('concentracion');
        });
        $schema->create('lote', static function (Blueprint $table): void {
            $table->id('id_lote');
            $table->string('codigo_lote');
            $table->date('fecha_vencimiento')->nullable();
            $table->unsignedBigInteger('cantidad_disponible')->default(0);
            $table->foreignId('id_producto')->nullable()->constrained('producto', 'id_producto')->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('id_posicion')->constrained('posicion', 'id_posicion')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function rutasAdministrativas(): iterable
    {
        $estante = self::BASE.'/estantes/1';
        $fila = $estante.'/filas/2';
        $posicion = $fila.'/posiciones/3';
        yield 'listado' => ['GET', self::BASE];
        yield 'alta de estante' => ['GET', self::BASE.'/estantes/nuevo'];
        yield 'guardar estante' => ['POST', self::BASE.'/estantes'];
        yield 'detalle de estante' => ['GET', $estante];
        yield 'edición de estante' => ['GET', $estante.'/editar'];
        yield 'actualizar estante' => ['PATCH', $estante];
        yield 'eliminar estante' => ['DELETE', $estante];
        yield 'alta de fila' => ['GET', $estante.'/filas/nueva'];
        yield 'guardar fila' => ['POST', $estante.'/filas'];
        yield 'edición de fila' => ['GET', $fila.'/editar'];
        yield 'actualizar fila' => ['PATCH', $fila];
        yield 'eliminar fila' => ['DELETE', $fila];
        yield 'alta de posición' => ['GET', $fila.'/posiciones/nueva'];
        yield 'guardar posición' => ['POST', $fila.'/posiciones'];
        yield 'edición de posición' => ['GET', $posicion.'/editar'];
        yield 'actualizar posición' => ['PATCH', $posicion];
        yield 'eliminar posición' => ['DELETE', $posicion];
    }

    #[DataProvider('rutasAdministrativas')]
    public function test_routes_require_authentication_and_administrator_permission(string $metodo, string $url): void
    {
        $posicion = Posicion::factory()->create();
        $this->assertSame([1, 1, 1], [$posicion->fila->estante->getKey(), $posicion->fila->getKey(), $posicion->getKey()]);

        $this->json($metodo, $url, ['codigo' => 'X', 'ubicacion' => 'Depósito'])->assertUnauthorized();
        $this->actingAs($this->cuenta('Vendedor'))->json($metodo, $url, ['codigo' => 'X', 'ubicacion' => 'Depósito'])->assertForbidden();

        $this->assertDatabaseCount('estante', 1);
        $this->assertDatabaseCount('fila', 1);
        $this->assertDatabaseCount('posicion', 1);
    }

    #[TestWith(['usuario'])]
    #[TestWith(['empleado'])]
    #[TestWith(['rol'])]
    public function test_inactive_administrator_cannot_write(string $origen): void
    {
        $admin = $this->cuenta();
        $objetivo = ['usuario' => $admin, 'empleado' => $admin->empleado, 'rol' => $admin->rol][$origen];
        $objetivo->estado = 'INACTIVO';

        $this->actingAs($admin)->post(self::BASE.'/estantes', ['codigo' => 'E1', 'ubicacion' => 'Depósito'])->assertRedirectToRoute('login');
        $this->assertGuest();
        $this->assertDatabaseEmpty('estante');
    }

    public function test_the_service_rejects_inactive_or_non_administrator_actors(): void
    {
        $this->expectException(AuthorizationException::class);

        app(UbicacionAdministracionService::class)->guardarEstante(['codigo' => 'E1', 'ubicacion' => 'Depósito'], $this->cuenta('Vendedor'));
    }

    public function test_a_shelf_its_rows_and_positions_are_registered_in_order(): void
    {
        $this->actingAs($this->cuenta());
        $this->get(self::BASE)->assertOk()->assertSee('Estante → Fila → Posición')->assertSee('No hay estantes con estos criterios.');
        $this->get(self::BASE.'/estantes/nuevo')->assertOk()->assertSee('Nuevo estante')->assertSee('name="_token"', false)
            ->assertSee('name="ubicacion"', false)->assertDontSee('name="estado"', false);

        $this->post(self::BASE.'/estantes', ['codigo' => '  E1  ', 'ubicacion' => ' Sala de ventas ', 'descripcion' => '   '])
            ->assertRedirect(self::BASE.'/estantes/1')->assertSessionHas('status', 'Estante registrado. Ahora puedes agregar sus filas.');
        $estante = Estante::sole();
        $this->assertSame(['E1', 'Sala de ventas', null], [$estante->codigo, $estante->ubicacion, $estante->descripcion]);

        $this->get(self::BASE.'/estantes/1')->assertOk()->assertSee('Estante E1')->assertSee('Este estante aún no tiene filas.')
            ->assertSee('Eliminar estante sin filas');
        $this->get(self::BASE.'/estantes/1/filas/nueva')->assertOk()->assertSee('Nueva fila del estante E1')->assertDontSee('name="ubicacion"', false);
        $this->post(self::BASE.'/estantes/1/filas', ['codigo' => ' F1 ', 'descripcion' => ' Nivel superior '])
            ->assertRedirect(self::BASE.'/estantes/1#fila-1')->assertSessionHas('status', 'Fila registrada. Ahora puedes agregar sus posiciones.');
        $fila = Fila::sole();
        $this->assertSame(['F1', 'Nivel superior', $estante->getKey()], [$fila->codigo, $fila->descripcion, $fila->id_estante]);

        $alta = self::BASE.'/estantes/1/filas/1/posiciones/nueva';
        $this->get($alta)->assertOk()->assertSee('Nueva posición de la fila F1')->assertSee('Esta fila aún no tiene posiciones.');
        $this->post(self::BASE.'/estantes/1/filas/1/posiciones', ['codigo' => 'P2'])
            ->assertRedirect($alta)->assertSessionHas('status', 'Posición P2 registrada. Puedes registrar la siguiente o volver al estante.');
        $this->post(self::BASE.'/estantes/1/filas/1/posiciones', ['codigo' => 'P1', 'descripcion' => 'Refrigerados'])->assertRedirect($alta);
        $this->get($alta)->assertOk()->assertSee('Posiciones ya registradas en esta fila: P1, P2.');

        $this->get(self::BASE.'/estantes/1')->assertOk()->assertSeeInOrder(['Fila F1', 'Nivel superior', 'P1', 'Refrigerados', 'P2'])
            ->assertSee('Eliminar posición sin lotes')->assertDontSee('Eliminar estante sin filas')->assertDontSee('Eliminar fila sin posiciones');
        $this->get(self::BASE)->assertOk()->assertSee('E1')->assertSee('Sala de ventas')->assertSee('No se elimina: tiene filas registradas.');
        $this->assertSame(['P1', 'P2'], Posicion::query()->where('id_fila', $fila->getKey())->orderBy('codigo')->pluck('codigo')->all());
    }

    public function test_edits_keep_the_hierarchy_and_their_own_code(): void
    {
        $posicion = Posicion::factory()->create(['codigo' => 'P1']);
        $fila = $posicion->fila;
        $estante = $fila->estante;
        DB::table('lote')->insert(['codigo_lote' => 'L-01', 'id_posicion' => $posicion->getKey()]);
        $this->actingAs($this->cuenta());
        $rutaEstante = self::BASE.'/estantes/'.$estante->getKey();
        $rutaFila = $rutaEstante.'/filas/'.$fila->getKey();
        $rutaPosicion = $rutaFila.'/posiciones/'.$posicion->getKey();

        $this->get($rutaEstante.'/editar')->assertOk()->assertSee('value="'.$estante->codigo.'"', false)->assertSee('name="_method" value="PATCH"', false)
            ->assertSee('Este estante tiene 1 fila y 1 posición.');
        $this->patch($rutaEstante, ['codigo' => $estante->codigo, 'ubicacion' => 'Depósito', 'descripcion' => 'Metálico'])
            ->assertRedirect($rutaEstante)->assertSessionHas('status', 'Estante actualizado correctamente.');
        $this->get($rutaFila.'/editar')->assertOk()->assertSee('Esta fila tiene 1 posición.');
        $this->patch($rutaFila, ['codigo' => 'F-A'])->assertRedirect($rutaEstante.'#fila-'.$fila->getKey());
        $this->get($rutaPosicion.'/editar')->assertOk()->assertSee('Esta posición tiene 1 lote registrado.');
        $this->patch($rutaPosicion, ['codigo' => 'p1', 'descripcion' => 'Caja fuerte'])
            ->assertRedirect($rutaEstante.'#fila-'.$fila->getKey())->assertSessionHas('status', 'Posición actualizada correctamente.');

        $this->assertSame(['Depósito', 'Metálico'], [$estante->refresh()->ubicacion, $estante->descripcion]);
        $this->assertSame(['F-A', $estante->getKey()], [$fila->refresh()->codigo, $fila->id_estante]);
        $this->assertSame(['p1', 'Caja fuerte', $fila->getKey()], [$posicion->refresh()->codigo, $posicion->descripcion, $posicion->id_fila]);
        $this->assertSame($posicion->getKey(), DB::table('lote')->value('id_posicion'));
        $this->get($rutaEstante)->assertOk()->assertSee('No se elimina: tiene lotes registrados.')->assertDontSee('Eliminar posición sin lotes');
    }

    public function test_codes_are_unique_only_within_their_parent(): void
    {
        $e1 = Estante::factory()->create(['codigo' => ' E1 ']);
        $e2 = Estante::factory()->create(['codigo' => 'E2']);
        $f1 = Fila::factory()->for($e1)->create(['codigo' => 'F1']);
        $f2 = Fila::factory()->for($e1)->create(['codigo' => 'F2']);
        Posicion::factory()->for($f1)->create(['codigo' => 'P1']);
        $p2 = Posicion::factory()->for($f1)->create(['codigo' => 'P2']);
        $this->actingAs($this->cuenta());
        $estantes = self::BASE.'/estantes';

        $this->postJson($estantes, ['codigo' => 'e1', 'ubicacion' => 'Depósito'])->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => 'Ya existe un estante con este código.']);
        $this->patchJson($estantes.'/'.$e2->getKey(), ['codigo' => 'E1', 'ubicacion' => 'Depósito'])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->postJson($estantes.'/'.$e1->getKey().'/filas', ['codigo' => 'f1'])->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => 'Ya existe una fila con este código en el estante.']);
        $this->patchJson($estantes.'/'.$e1->getKey().'/filas/'.$f2->getKey(), ['codigo' => 'F1'])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->postJson($estantes.'/'.$e1->getKey().'/filas/'.$f1->getKey().'/posiciones', ['codigo' => ' p1 '])->assertUnprocessable()
            ->assertJsonValidationErrors(['codigo' => 'Ya existe una posición con este código en la fila.']);
        $this->patchJson($estantes.'/'.$e1->getKey().'/filas/'.$f1->getKey().'/posiciones/'.$p2->getKey(), ['codigo' => 'P1'])->assertUnprocessable()->assertJsonValidationErrors('codigo');

        $this->post($estantes.'/'.$e2->getKey().'/filas', ['codigo' => 'F1'])->assertRedirect();
        $this->post($estantes.'/'.$e1->getKey().'/filas/'.$f2->getKey().'/posiciones', ['codigo' => 'P1'])->assertRedirect();
        $this->assertSame(['E2', 'F2', 'P2'], [$e2->refresh()->codigo, $f2->refresh()->codigo, $p2->refresh()->codigo]);
        $this->assertDatabaseCount('estante', 2);
        $this->assertDatabaseCount('fila', 3);
        $this->assertDatabaseCount('posicion', 3);
    }

    public function test_a_unique_index_violation_is_reported_as_a_code_error(): void
    {
        Estante::factory()->create(['codigo' => 'E1']);
        DB::connection()->getPdo()->sqliteCreateFunction('LOWER', static fn (?string $valor): string => bin2hex(random_bytes(8)), 1);
        $this->assertNotSame(DB::selectOne("SELECT LOWER('E1') AS a")->a, DB::selectOne("SELECT LOWER('E1') AS b")->b, 'La comprobación previa debe fallar para llegar al índice único.');

        $this->actingAs($this->cuenta())->postJson(self::BASE.'/estantes', ['codigo' => 'E1', 'ubicacion' => 'Depósito'])
            ->assertUnprocessable()->assertJsonValidationErrors(['codigo' => 'Ya existe un estante con este código.']);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseCount('estante', 1);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function datosInvalidos(): iterable
    {
        yield 'código vacío' => ['/estantes', ['codigo' => '   ', 'ubicacion' => 'Depósito'], 'codigo'];
        yield 'código largo' => ['/estantes', ['codigo' => str_repeat('c', 256), 'ubicacion' => 'Depósito'], 'codigo'];
        yield 'código no textual' => ['/estantes', ['codigo' => ['E1'], 'ubicacion' => 'Depósito'], 'codigo'];
        yield 'ubicación obligatoria' => ['/estantes', ['codigo' => 'E1', 'ubicacion' => ' '], 'ubicacion'];
        yield 'ubicación larga' => ['/estantes', ['codigo' => 'E1', 'ubicacion' => str_repeat('u', 256)], 'ubicacion'];
        yield 'límite de bytes de TEXT' => ['/estantes', ['codigo' => 'E1', 'ubicacion' => 'Depósito', 'descripcion' => str_repeat('é', 32768)], 'descripcion'];
        yield 'clave primaria manipulada' => ['/estantes', ['codigo' => 'E1', 'ubicacion' => 'Depósito', 'id_estante' => 9], 'id_estante'];
        yield 'ubicación en una fila' => ['/estantes/1/filas', ['codigo' => 'F1', 'ubicacion' => 'Depósito'], 'ubicacion'];
        yield 'estante manipulado en una fila' => ['/estantes/1/filas', ['codigo' => 'F1', 'id_estante' => 2], 'id_estante'];
        yield 'fila manipulada en una posición' => ['/estantes/1/filas/1/posiciones', ['codigo' => 'P1', 'id_fila' => 2], 'id_fila'];
        yield 'código de posición vacío' => ['/estantes/1/filas/1/posiciones', ['codigo' => ''], 'codigo'];
    }

    /** @param array<string, mixed> $datos */
    #[DataProvider('datosInvalidos')]
    public function test_invalid_or_unknown_fields_do_not_persist(string $ruta, array $datos, string $campo): void
    {
        $fila = Fila::factory()->create(['codigo' => 'F0']);
        Estante::factory()->create();

        $this->actingAs($this->cuenta())->postJson(self::BASE.$ruta, $datos)->assertUnprocessable()->assertJsonValidationErrors($campo);

        $this->assertDatabaseCount('estante', 2);
        $this->assertSame(['F0'], Fila::query()->pluck('codigo')->all());
        $this->assertDatabaseEmpty('posicion');
        $this->assertSame($fila->id_estante, $fila->refresh()->id_estante);
    }

    public function test_rows_and_positions_cannot_be_reached_through_another_parent(): void
    {
        $posicion = Posicion::factory()->create();
        $ajena = Fila::factory()->create();
        $fila = $posicion->fila;
        $this->actingAs($this->cuenta());
        $otroEstante = self::BASE.'/estantes/'.$ajena->id_estante;
        $otraFila = self::BASE.'/estantes/'.$fila->id_estante.'/filas/'.$ajena->getKey();

        $this->get($otroEstante.'/filas/'.$fila->getKey().'/editar')->assertNotFound();
        $this->patchJson($otroEstante.'/filas/'.$fila->getKey(), ['codigo' => 'X'])->assertNotFound();
        $this->deleteJson($otroEstante.'/filas/'.$ajena->getKey().'/posiciones/'.$posicion->getKey())->assertNotFound();
        $this->get($otraFila.'/posiciones/'.$posicion->getKey().'/editar')->assertNotFound();
        $this->patchJson($otraFila.'/posiciones/'.$posicion->getKey(), ['codigo' => 'X'])->assertNotFound();
        $this->postJson($otroEstante.'/filas/'.$fila->getKey().'/posiciones', ['codigo' => 'X'])->assertNotFound();
        $this->get($otroEstante.'/filas/'.$fila->getKey().'/posiciones/nueva')->assertNotFound();
        $this->get(self::BASE.'/estantes/999')->assertNotFound();
        $this->get(self::BASE.'/estantes/999/filas/nueva')->assertNotFound();
        $this->postJson(self::BASE.'/estantes/999/filas', ['codigo' => 'X'])->assertNotFound();
        $this->get(self::BASE.'/estantes/abc')->assertNotFound();

        $this->assertDatabaseCount('posicion', 1);
        $this->assertNotSame('X', $fila->refresh()->codigo);
        $this->assertNotSame('X', $posicion->refresh()->codigo);
    }

    public function test_only_empty_locations_can_be_deleted(): void
    {
        $posicion = Posicion::factory()->create();
        $fila = $posicion->fila;
        $estante = $fila->estante;
        DB::table('lote')->insert(['codigo_lote' => 'L-01', 'id_posicion' => $posicion->getKey()]);
        $vacia = Posicion::factory()->for($fila)->create();
        $this->actingAs($this->cuenta());
        $rutaEstante = self::BASE.'/estantes/'.$estante->getKey();
        $rutaFila = $rutaEstante.'/filas/'.$fila->getKey();

        $this->deleteJson($rutaEstante)->assertUnprocessable()->assertJsonValidationErrors(['eliminar' => 'Este estante tiene filas registradas. Elimina primero sus filas vacías.']);
        $this->deleteJson($rutaFila)->assertUnprocessable()->assertJsonValidationErrors(['eliminar' => 'Esta fila tiene posiciones registradas. Elimina primero sus posiciones sin lotes.']);
        $this->deleteJson($rutaFila.'/posiciones/'.$posicion->getKey())->assertUnprocessable()
            ->assertJsonValidationErrors(['eliminar' => 'Esta posición tiene lotes registrados. Se conserva para no perder su historial.']);
        $this->assertDatabaseCount('posicion', 2);

        $this->delete($rutaFila.'/posiciones/'.$vacia->getKey())->assertRedirect($rutaEstante.'#fila-'.$fila->getKey())
            ->assertSessionHas('status', 'Posición eliminada correctamente.');
        DB::table('lote')->delete();
        $this->delete($rutaFila.'/posiciones/'.$posicion->getKey())->assertRedirect();
        $this->delete($rutaFila)->assertRedirect($rutaEstante)->assertSessionHas('status', 'Fila eliminada correctamente.');
        $this->delete($rutaEstante)->assertRedirect(self::BASE)->assertSessionHas('status', 'Estante eliminado correctamente.');
        $this->assertDatabaseEmpty('posicion');
        $this->assertDatabaseEmpty('fila');
        $this->assertDatabaseEmpty('estante');
    }

    public function test_each_position_lists_the_lots_it_holds_in_stock(): void
    {
        $posicion = Posicion::factory()->create(['codigo' => 'P1']);
        $fila = $posicion->fila;
        $estante = $fila->estante;
        $agotada = Posicion::factory()->for($fila)->create(['codigo' => 'P2']);
        Posicion::factory()->for($fila)->create(['codigo' => 'P3']);
        DB::table('producto')->insert([['nombre' => 'Paracetamol', 'concentracion' => '500 mg'], ['nombre' => 'Amoxicilina', 'concentracion' => '250 mg/5 mL']]);
        DB::table('lote')->insert([
            ['codigo_lote' => 'AMX-9', 'fecha_vencimiento' => '2028-03-31', 'cantidad_disponible' => 4, 'id_producto' => 2, 'id_posicion' => $posicion->getKey()],
            ['codigo_lote' => 'PCT-1', 'fecha_vencimiento' => '2027-01-31', 'cantidad_disponible' => 250, 'id_producto' => 1, 'id_posicion' => $posicion->getKey()],
            ['codigo_lote' => 'PCT-0', 'fecha_vencimiento' => '2026-06-30', 'cantidad_disponible' => 0, 'id_producto' => 1, 'id_posicion' => $agotada->getKey()],
        ]);
        $this->actingAs($this->cuenta());

        $this->get(self::BASE.'/estantes/'.$estante->getKey())->assertOk()->assertSee('Lotes en existencia')
            ->assertSeeInOrder(['P1', 'Paracetamol', '500 mg · Lote PCT-1 · vence 31/01/2027', 'Amoxicilina', 'Lote AMX-9 · vence 31/03/2028',
                'P2', 'Solo lotes agotados', 'No se elimina: tiene lotes registrados.', 'P3', 'Vacía', 'Eliminar posición sin lotes'])
            ->assertSee('href="'.route('inventario.lotes.show', ['producto' => 1, 'lote' => 2]).'"', false)->assertDontSee('PCT-0');
    }

    public function test_search_and_pagination_use_stable_order_and_preserve_the_filter(): void
    {
        Estante::factory()->create(['codigo' => 'E3', 'ubicacion' => 'Depósito', 'descripcion' => '50%_!']);
        $e1 = Estante::factory()->create(['codigo' => 'E1', 'ubicacion' => 'Sala de ventas']);
        $e2 = Estante::factory()->create(['codigo' => 'E2', 'ubicacion' => 'Sala de ventas']);
        Posicion::factory()->count(2)->for(Fila::factory()->for($e1))->create();
        $this->actingAs($this->cuenta());

        $resultado = $this->get(self::BASE.'?'.http_build_query(['buscar' => 'sala', 'por_pagina' => 1, 'pagina' => 2]))->assertOk();
        $estantes = $resultado->viewData('estantes');
        $this->assertSame(2, $estantes->total());
        $this->assertSame([$e2->getKey()], $estantes->getCollection()->modelKeys());
        $this->assertStringContainsString('buscar=sala', $estantes->url(1));
        $this->get(self::BASE.'?buscar=sala')->assertOk()->assertViewHas('estantes', static fn ($pagina): bool => $pagina->getCollection()->map->only(['codigo', 'filas_count', 'posiciones_count'])->all() === [
            ['codigo' => 'E1', 'filas_count' => 1, 'posiciones_count' => 2], ['codigo' => 'E2', 'filas_count' => 0, 'posiciones_count' => 0],
        ]);
        $this->get(self::BASE.'?buscar=50%25_!')->assertOk()->assertSee('E3')->assertDontSee('Sala de ventas');
        $this->getJson(self::BASE.'?por_pagina=0')->assertUnprocessable()->assertJsonValidationErrors('por_pagina');
    }

    #[TestWith(['POST', '/estantes'])]
    #[TestWith(['PATCH', '/estantes/1'])]
    #[TestWith(['DELETE', '/estantes/1'])]
    public function test_mutations_require_csrf(string $metodo, string $ruta): void
    {
        Estante::factory()->create(['codigo' => 'E1']);
        $this->app->bind(PreventRequestForgery::class, fn (): PreventRequestForgery => new class($this->app, $this->app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->actingAs($this->cuenta())->call($metodo, self::BASE.$ruta, ['codigo' => 'E9', 'ubicacion' => 'Depósito'])->assertStatus(419);
        $this->assertSame(['E1'], Estante::query()->pluck('codigo')->all());
    }

    public function test_lot_forms_list_positions_with_their_shelf_and_row(): void
    {
        $deposito = Estante::factory()->create(['codigo' => 'B', 'ubicacion' => 'Depósito']);
        $sala = Estante::factory()->create(['codigo' => 'A', 'ubicacion' => 'Sala de ventas']);
        Posicion::factory()->for(Fila::factory()->for($deposito)->create(['codigo' => '1']))->create(['codigo' => '01']);
        $fila = Fila::factory()->for($sala)->create(['codigo' => '2']);
        Posicion::factory()->for($fila)->create(['codigo' => '02', 'descripcion' => 'Refrigerados']);
        Posicion::factory()->for($fila)->create(['codigo' => '01']);

        $posiciones = app(InventarioConsultaService::class)->posiciones();

        $this->assertSame(['Estante A · Fila 2 · Posición 01', 'Estante A · Fila 2 · Posición 02', 'Estante B · Fila 1 · Posición 01'], array_column($posiciones, 'etiqueta'));
        $this->assertSame([null, 'Refrigerados', null], array_column($posiciones, 'descripcion'));
        $this->assertSame('Estante A · Fila 2 · Posición 01', Posicion::etiqueta('A', '2', '01'));
    }

    private function cuenta(string $rol = 'Administrador'): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $registro = User::factory()->make(['id_usuario' => 1, 'id_rol' => 2, 'id_empleado' => 3]);
        $user->setRawAttributes($registro->getAttributes(), true);
        $user->setRelation('empleado', Empleado::factory()->make(['id_empleado' => 3, 'estado' => 'ACTIVO']));
        $user->setRelation('rol', Rol::factory()->make(['id_rol' => 2, 'nombre' => $rol, 'estado' => 'ACTIVO']));
        $user->shouldReceive('load')->with(['empleado', 'rol'])->andReturnSelf();

        return $user;
    }
}
