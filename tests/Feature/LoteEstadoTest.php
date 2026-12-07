<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Rol;
use App\Models\User;
use App\Services\InventarioFifoService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

/**
 * Bloqueo y desbloqueo manual de lotes desde la página del lote. Corre en SQLite con el esquema del
 * diccionario y comprueba que solo cambia `lote.estado`: existencias, cantidades y movimientos quedan igual.
 */
class LoteEstadoTest extends TestCase
{
    use EsquemaCanitoSqlite;

    private User $administrador;

    private int $producto;

    private int $unidad;

    private int $posicion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'America/La_Paz'));
        $this->administrador = User::factory()->create();
        $this->producto = $this->productoConUnidad('Amoxicilina', 1);
        $estante = DB::table('estante')->insertGetId(['codigo' => 'E1', 'ubicacion' => 'Mostrador']);
        $fila = DB::table('fila')->insertGetId(['codigo' => 'F1', 'id_estante' => $estante]);
        $this->posicion = DB::table('posicion')->insertGetId(['codigo' => 'P1', 'id_fila' => $fila]);
    }

    public function test_an_administrator_blocks_an_active_lot_without_touching_its_stock(): void
    {
        $lote = $this->lote('L-ACTIVO', '2027-06-30', 12);

        $this->actingAs($this->administrador)->get($this->url($lote))->assertOk()
            ->assertSeeInOrder(['Estado del lote', 'ACTIVO', 'Bloquear este lote', 'Confirmar bloqueo']);
        $response = $this->post($this->url($lote).'/bloqueo');

        $response->assertRedirect($this->url($lote))->assertSessionHas('status', 'Lote bloqueado. No se usará en ventas ni en salidas FIFO hasta que lo desbloquees. Sus existencias no cambian.');
        $this->assertSame(['BLOQUEADO', 12, 12], $this->estado($lote));
        $this->assertSame(12, (int) DB::table('existencia_presentacion')->where('id_lote', $lote)->value('cantidad'));
        $this->assertSame(0, DB::table('movimiento_presentacion')->count());
        $this->assertNotContains((string) $lote, $this->lotesParaVender());
        $this->get($this->url($lote))->assertOk()->assertSeeInOrder(['Estado del lote', 'BLOQUEADO', 'Desbloquear este lote', 'Confirmar desbloqueo']);
    }

    public function test_a_blocked_lot_goes_back_to_sale_when_it_is_unblocked(): void
    {
        $lote = $this->lote('L-BLOQ', '2027-06-30', 5, 'BLOQUEADO');
        $this->assertNotContains((string) $lote, $this->lotesParaVender());

        $this->actingAs($this->administrador)->post($this->url($lote).'/desbloqueo')
            ->assertRedirect($this->url($lote))->assertSessionHas('status', 'Lote desbloqueado. Vuelve a usarse en ventas y salidas FIFO por orden de vencimiento.');

        $this->assertSame(['ACTIVO', 5, 5], $this->estado($lote));
        $this->assertContains((string) $lote, $this->lotesParaVender());
    }

    public function test_an_expired_lot_cannot_be_unblocked(): void
    {
        $lote = $this->lote('L-VENCIDO', '2026-12-06', 5, 'BLOQUEADO');

        $this->actingAs($this->administrador)->get($this->url($lote))->assertOk()
            ->assertSee('No se puede desbloquear.')->assertSee('El lote está vencido y no puede volver a la venta.')->assertDontSee('Confirmar desbloqueo');
        $this->from($this->url($lote))->post($this->url($lote).'/desbloqueo')
            ->assertRedirect($this->url($lote))->assertSessionHasErrors(['estado' => 'El lote está vencido y no puede volver a la venta. Retira sus existencias con un ajuste de salida.']);

        $this->assertSame('BLOQUEADO', $this->estado($lote)[0]);
    }

    public function test_a_lot_expiring_today_can_still_be_unblocked(): void
    {
        $lote = $this->lote('L-HOY', '2026-12-07', 5, 'BLOQUEADO');

        $this->actingAs($this->administrador)->post($this->url($lote).'/desbloqueo')->assertSessionHasNoErrors();

        $this->assertSame('ACTIVO', $this->estado($lote)[0]);
    }

    public function test_a_lot_without_the_required_expiry_date_cannot_be_unblocked(): void
    {
        $lote = $this->lote('L-SIN-FECHA', null, 5, 'BLOQUEADO');

        $this->actingAs($this->administrador)->post($this->url($lote).'/desbloqueo')
            ->assertSessionHasErrors(['estado' => 'El producto exige fecha de vencimiento y este lote no la tiene, así que no puede volver a la venta.']);

        $this->assertSame('BLOQUEADO', $this->estado($lote)[0]);
    }

    public function test_only_the_matching_state_can_change(): void
    {
        $activo = $this->lote('L-A', '2027-06-30', 5);
        $bloqueado = $this->lote('L-B', '2027-06-30', 5, 'BLOQUEADO');
        $pendiente = $this->lote('L-P', '2027-06-30', 0, 'PENDIENTE');
        $this->actingAs($this->administrador);

        $this->post($this->url($bloqueado).'/bloqueo')->assertSessionHasErrors(['estado' => 'El lote ya está bloqueado.']);
        $this->post($this->url($activo).'/desbloqueo')->assertSessionHasErrors(['estado' => 'El lote ya está activo.']);
        $this->post($this->url($pendiente).'/bloqueo')->assertSessionHasErrors(['estado' => 'Solo se puede bloquear un lote ACTIVO. Este lote está PENDIENTE.']);
        $this->post($this->url($pendiente).'/desbloqueo')->assertSessionHasErrors(['estado' => 'Solo se puede desbloquear un lote BLOQUEADO. Este lote está PENDIENTE.']);

        $this->assertSame(['ACTIVO', 'BLOQUEADO', 'PENDIENTE'], [$this->estado($activo)[0], $this->estado($bloqueado)[0], $this->estado($pendiente)[0]]);
        $this->get($this->url($pendiente))->assertOk()->assertSee('No se bloquea ni se desbloquea desde aquí.')->assertDontSee('Confirmar bloqueo');
    }

    public function test_a_lot_of_another_product_is_not_found(): void
    {
        $lote = $this->lote('L-AJENO', '2027-06-30', 5);
        $otro = $this->productoConUnidad('Ibuprofeno', 0);

        $this->actingAs($this->administrador)->post("/inventario/productos/{$otro}/lotes/{$lote}/bloqueo")->assertNotFound();

        $this->assertSame('ACTIVO', $this->estado($lote)[0]);
    }

    public function test_only_active_administrators_change_lot_states(): void
    {
        $lote = $this->lote('L-PERMISOS', '2027-06-30', 5);

        $this->post($this->url($lote).'/bloqueo')->assertRedirectToRoute('login');
        $vendedor = User::factory()->for(Rol::factory(), 'rol')->create();
        $this->actingAs($vendedor)->post($this->url($lote).'/bloqueo')->assertForbidden();

        $this->assertSame('ACTIVO', $this->estado($lote)[0]);
    }

    private function productoConUnidad(string $nombre, int $requiereVencimiento): int
    {
        $categoria = DB::table('categoria')->value('id_categoria') ?? DB::table('categoria')->insertGetId(['nombre' => 'General', 'estado' => 'ACTIVO']);
        $forma = DB::table('forma_farmaceutica')->value('id_forma_farmaceutica') ?? DB::table('forma_farmaceutica')->insertGetId(['nombre' => 'Cápsula']);
        $medida = DB::table('umedida')->value('id_medida') ?? DB::table('umedida')->insertGetId(['nombre' => 'Miligramo', 'sigla' => 'mg']);
        $producto = DB::table('producto')->insertGetId(['nombre' => $nombre, 'concentracion' => '500 mg', 'contenido' => '1', 'estado' => 'ACTIVO',
            'stock_minimo' => 0, 'id_categoria' => $categoria, 'id_forma_farmaceutica' => $forma, 'id_medida' => $medida, 'requiere_vencimiento' => $requiereVencimiento]);
        $unidad = DB::table('unidad_comercial')->insertGetId(['nombre' => 'Cápsula', 'sigla' => 'CAP', 'estado' => 'ACTIVO', 'factor_conversion_base' => 1,
            'precio_venta' => '2.0000', 'habilitada_compra' => 1, 'habilitada_venta' => 1, 'id_producto' => $producto, 'es_unidad_base' => 1]);
        if (! isset($this->unidad)) {
            $this->unidad = $unidad;
        }

        return $producto;
    }

    private function lote(string $codigo, ?string $vencimiento, int $cantidad, string $estado = 'ACTIVO'): int
    {
        $lote = DB::table('lote')->insertGetId(['codigo_lote' => $codigo, 'fecha_vencimiento' => $vencimiento, 'cantidad_disponible' => $cantidad,
            'cantidad_inicial' => max($cantidad, 1), 'estado' => $estado, 'id_posicion' => $this->posicion, 'id_producto' => $this->producto]);
        DB::table('existencia_presentacion')->insert(['cantidad' => $cantidad, 'id_lote' => $lote, 'id_producto' => $this->producto, 'id_unidad_comercial' => $this->unidad]);

        return $lote;
    }

    private function url(int $lote): string
    {
        return route('inventario.lotes.show', ['producto' => $this->producto, 'lote' => $lote]);
    }

    /** @return array{0: string, 1: int, 2: int} estado, disponible e inicial */
    private function estado(int $lote): array
    {
        $fila = DB::table('lote')->where('id_lote', $lote)->first();

        return [$fila->estado, (int) $fila->cantidad_disponible, (int) $fila->cantidad_inicial];
    }

    /** @return list<string> lotes que ventas y salidas FIFO pueden usar */
    private function lotesParaVender(): array
    {
        return app(InventarioFifoService::class)->lotesVigentes(Producto::query()->findOrFail($this->producto))
            ->map(static fn ($lote): string => (string) $lote->getKey())->values()->all();
    }
}
