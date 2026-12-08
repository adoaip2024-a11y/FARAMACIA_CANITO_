<?php

namespace Tests\Feature;

use App\Models\Rol;
use App\Models\User;
use App\Services\PanelResumenService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\EsquemaCanitoSqlite;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use EsquemaCanitoSqlite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crearEsquemaCanito();
    }

    public function test_visitors_cannot_access_the_administration_panel(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_active_administrators_can_view_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewIs('dashboard')
            ->assertSee($user->empleado->fullName())
            ->assertSee($user->login)
            ->assertSee('Administrador')
            ->assertSee('Cerrar sesión');
    }

    public function test_authenticated_users_are_redirected_from_home_to_the_panel(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('home'));

        $response->assertRedirectToRoute('dashboard');
    }

    public function test_vendedor_entra_a_su_inicio_sin_consultar_el_resumen_administrativo(): void
    {
        $this->mock(PanelResumenService::class)->shouldNotReceive('resumen');
        $user = User::factory()->for(Rol::factory(), 'rol')->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewIs('cuenta.inicio')->assertSee('Mis ventas y comprobantes')
            ->assertSee($user->empleado->fullName())->assertDontSee('Panel de administración')->assertViewMissing('resumen');
        $this->get(route('compras.index'))->assertForbidden();
        $this->get(route('personal.index'))->assertForbidden();
    }

    public function test_otro_cargo_activo_solo_ve_su_cuenta(): void
    {
        $user = User::factory()->for(Rol::factory()->state(['nombre' => 'Auxiliar']), 'rol')->create();
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertViewIs('cuenta.inicio')
            ->assertSee('Cambiar mi contraseña')->assertDontSee('Nueva venta')->assertViewMissing('resumen');
        $this->get(route('ventas.create'))->assertForbidden();
    }

    #[TestWith(['usuario', 'id_usuario'])]
    #[TestWith(['empleado', 'id_empleado'])]
    #[TestWith(['rol', 'id_rol'])]
    public function test_inactive_accounts_lose_access_even_with_an_existing_session(string $table, string $key): void
    {
        $user = User::factory()->create();
        DB::table($table)->where($key, $user->getAttribute($key))->update(['estado' => 'INACTIVO']);

        $response = $this->actingAs($user->fresh())->get(route('dashboard'));

        $response->assertRedirectToRoute('login')->assertSessionHasErrors([
            'login' => 'Tu cuenta no está activa. Comunícate con el administrador.',
        ]);
        $this->assertGuest();
    }

    public function test_the_panel_escapes_employee_names_and_logins(): void
    {
        $dangerousName = '<script>alert("name")</script>';
        $dangerousLogin = '<script>alert("email")</script>';
        $user = User::factory()->create(['login' => $dangerousLogin]);
        $user->empleado->update(['nombre' => $dangerousName]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee($dangerousName)
            ->assertSee($dangerousLogin)
            ->assertDontSee($dangerousName, escape: false)
            ->assertDontSee($dangerousLogin, escape: false);
    }

    public function test_the_panel_summarizes_todays_sales_pending_purchases_low_stock_and_expiring_lots(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'America/La_Paz'));
        $user = User::factory()->create();
        $this->sembrarPanel((int) $user->getKey());

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewHas('resumen', function (array $resumen): bool {
            $this->assertSame(2, $resumen['ventas']['cantidad']);
            $this->assertSame('19.7500', $resumen['ventas']['total']);
            $this->assertSame([
                ['metodo' => 'EFECTIVO', 'pagos' => 2, 'monto' => '14.2500'],
                ['metodo' => 'Tarjeta', 'pagos' => 1, 'monto' => '5.5000'],
            ], $resumen['ventas']['cobros']);
            $this->assertSame(2, $resumen['compras']['total']);
            $this->assertSame(['F-100', 'F-200'], $resumen['compras']['lista']->pluck('nro_documento')->all());
            $this->assertSame(3, $resumen['stockBajo']['total']);
            $this->assertSame([['Alcohol', '0', '5', '5'], ['Vitamina C', '0', '3', '3'], ['Amoxicilina', '8', '20', '12']],
                array_map(static fn (array $f): array => [$f['producto']->nombre, $f['disponible'], $f['minimo'], $f['faltan']], $resumen['stockBajo']['lista']));
            $this->assertSame(['vencidos' => 1, 'hasta30' => 2, 'hasta60' => 1, 'hasta90' => 1], $resumen['vencimientos']['tramos']);
            $this->assertSame(5, $resumen['vencimientos']['total']);
            $this->assertSame([['AMX-VENCIDO', -6, 'vencidos'], ['GAS-HOY', 0, 'hasta30'], ['AMX-PRONTO', 10, 'hasta30'], ['IBU-50', 50, 'hasta60'], ['IBU-80', 80, 'hasta90']],
                array_map(static fn (array $f): array => [$f['lote']->codigo_lote, $f['dias'], $f['nivel']], $resumen['vencimientos']['lista']));

            return true;
        });
        $response->assertSee('Resumen del lunes 7 de diciembre de 2026')
            ->assertSeeInOrder(['Ventas de hoy', 'Bs', '19.75', '2 ventas confirmadas'])
            ->assertSeeInOrder(['Compras por recibir', '2', 'Pendientes'])
            ->assertSeeInOrder(['Productos con stock bajo', '3', 'Reponer'])
            ->assertSeeInOrder(['Lotes vencidos', '1', 'Retirar de la venta'])
            ->assertSeeInOrder(['Vencen en 30 días', '2', 'Revisar'])
            ->assertSeeInOrder(['AMX-VENCIDO', 'Vencido hace 6 días', '01/12/2026', 'Estante E1 · Fila F1 · Posición P1', 'GAS-HOY', 'Vence hoy', 'AMX-PRONTO', 'Vence en 10 días', 'Cápsula'])
            ->assertSeeInOrder(['Stock bajo el mínimo', 'Alcohol', 'Vitamina C', 'Amoxicilina', '12'])
            ->assertSeeInOrder(['F-100', 'Droguería Andina', '30/11/2026', 'Bs 120.00', 'F-200', 'Bs 35.50'])
            ->assertSeeInOrder(['Cobrado hoy', 'EFECTIVO', '2 pagos', 'Bs 14.25', 'Tarjeta', '1 pago', 'Bs 5.50'])
            ->assertSee(route('compras.index', ['estado' => 'BORRADOR']), false)
            ->assertSee(route('inventario.index', ['vencimiento' => 'vencidos']), false)
            ->assertSee(route('ventas.index', ['estado' => 'CONFIRMADA', 'desde' => '2026-12-07', 'hasta' => '2026-12-07']))
            ->assertDontSee('IBU-LEJOS')->assertDontSee('IBU-AGOTADO')->assertDontSee('F-300')->assertDontSee('Inactivo con mínimo')
            ->assertDontSee('19.7500')->assertDontSee('100.00');
    }

    public function test_the_panel_explains_when_there_is_nothing_to_report(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()
            ->assertSeeInOrder(['Ventas de hoy', 'Bs', '0.00', '0 ventas confirmadas'])
            ->assertSee('Todo recibido')
            ->assertSee('Stock suficiente')
            ->assertSee('No hay lotes con existencias que venzan en los próximos 90 días.')
            ->assertSee('Todos los productos activos alcanzan su stock mínimo.')
            ->assertSee('No hay compras pendientes de recepción.')
            ->assertSee('Todavía no hay cobros registrados hoy.')
            ->assertSee('Tu cuenta');
    }

    public function test_the_panel_lists_only_the_lots_that_expire_first(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'America/La_Paz'));
        $user = User::factory()->create();
        $producto = $this->productoPanel('Suero oral', 0, 1);
        $posicion = $this->posicionPanel();
        foreach (range(1, 10) as $n) {
            $this->lotePanel($producto, $posicion, sprintf('SUE-%02d', $n), CarbonImmutable::parse('2026-12-07')->addDays($n)->toDateString(), 1);
        }

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertViewHas('resumen', fn (array $r): bool => $r['vencimientos']['total'] === 10 && count($r['vencimientos']['lista']) === 8)
            ->assertSee('SUE-08')->assertDontSee('SUE-09')
            ->assertSee('Se muestran los 8 lotes que vencen primero.');
    }

    /** Escenario del 7 de diciembre de 2026 con ventas, compras, productos y lotes en distintos estados. */
    private function sembrarPanel(int $usuario): void
    {
        $posicion = $this->posicionPanel();
        $amoxicilina = $this->productoPanel('Amoxicilina', 20, 1, 'Cápsula');
        $this->lotePanel($amoxicilina, $posicion, 'AMX-VENCIDO', '2026-12-01', 5, 'BLOQUEADO');
        $this->lotePanel($amoxicilina, $posicion, 'AMX-PRONTO', '2026-12-17', 8);
        $ibuprofeno = $this->productoPanel('Ibuprofeno', 10, 1);
        $this->lotePanel($ibuprofeno, $posicion, 'IBU-50', '2027-01-26', 30);
        $this->lotePanel($ibuprofeno, $posicion, 'IBU-80', '2027-02-25', 4);
        $this->lotePanel($ibuprofeno, $posicion, 'IBU-LEJOS', '2027-12-31', 10);
        $this->lotePanel($ibuprofeno, $posicion, 'IBU-AGOTADO', '2026-12-10', 0);
        $this->productoPanel('Alcohol', 5, 0);
        $vitamina = $this->productoPanel('Vitamina C', 3, 1);
        $this->lotePanel($vitamina, $posicion, 'VIT-SIN-FECHA', null, 10);
        $gasa = $this->productoPanel('Gasa', 2, 1);
        $this->lotePanel($gasa, $posicion, 'GAS-HOY', '2026-12-07', 2);
        $this->productoPanel('Inactivo con mínimo', 50, 0, estado: 'INACTIVO');
        $this->productoPanel('Sin mínimo', 0, 0);

        $cliente = DB::table('cliente')->insertGetId(['nombre' => 'Cliente general']);
        $efectivo = DB::table('tipo_pago')->insertGetId(['nombre' => 'EFECTIVO', 'estado' => 'ACTIVO']);
        $tarjeta = DB::table('tipo_pago')->insertGetId(['nombre' => 'Tarjeta', 'estado' => 'ACTIVO']);
        foreach ([
            ['V-1', '2026-12-07', 'CONFIRMADA', '15.5000', [[$efectivo, '10.0000'], [$tarjeta, '5.5000']]],
            ['V-2', '2026-12-07', 'CONFIRMADA', '4.2500', [[$efectivo, '4.2500']]],
            ['V-AYER', '2026-12-06', 'CONFIRMADA', '100.0000', [[$efectivo, '100.0000']]],
            ['V-CANCELADA', '2026-12-07', 'CANCELADA', '50.0000', [[$efectivo, '50.0000']]],
        ] as [$numero, $fecha, $estado, $total, $pagos]) {
            $venta = DB::table('venta')->insertGetId(['fecha' => $fecha, 'hora' => '09:30:00', 'monto_total' => $total, 'nro_comprobante' => $numero,
                'estado' => $estado, 'id_usuario' => $usuario, 'id_cliente' => $cliente]);
            foreach ($pagos as [$tipo, $monto]) {
                DB::table('detalle_pago')->insert(['monto' => $monto, 'fecha_pago' => $fecha.' 13:30:00', 'id_tipo_pago' => $tipo, 'id_venta' => $venta]);
            }
        }

        $proveedor = DB::table('proveedor')->insertGetId(['nombre' => 'Droguería Andina']);
        foreach ([['F-200', '2026-12-05', 'BORRADOR', '35.5000'], ['F-100', '2026-11-30', 'BORRADOR', '120.0000'], ['F-300', '2026-12-01', 'CONFIRMADA', '80.0000']] as [$documento, $fecha, $estado, $total]) {
            DB::table('compra')->insert(['fecha' => $fecha, 'estado' => $estado, 'monto_total' => $total, 'nro_documento' => $documento,
                'id_usuario' => $usuario, 'id_proveedor' => $proveedor]);
        }
    }

    private function productoPanel(string $nombre, int $minimo, int $requiereVencimiento, string $base = 'Unidad', string $estado = 'ACTIVO'): int
    {
        $categoria = DB::table('categoria')->value('id_categoria') ?? DB::table('categoria')->insertGetId(['nombre' => 'General', 'estado' => 'ACTIVO']);
        $forma = DB::table('forma_farmaceutica')->value('id_forma_farmaceutica') ?? DB::table('forma_farmaceutica')->insertGetId(['nombre' => 'Sólido']);
        $medida = DB::table('umedida')->value('id_medida') ?? DB::table('umedida')->insertGetId(['nombre' => 'Miligramo', 'sigla' => 'mg']);
        $producto = DB::table('producto')->insertGetId(['nombre' => $nombre, 'concentracion' => '500 mg', 'contenido' => '1', 'estado' => $estado,
            'stock_minimo' => $minimo, 'id_categoria' => $categoria, 'id_forma_farmaceutica' => $forma, 'id_medida' => $medida, 'requiere_vencimiento' => $requiereVencimiento]);
        DB::table('unidad_comercial')->insert(['nombre' => $base, 'sigla' => 'UN', 'estado' => 'ACTIVO', 'factor_conversion_base' => 1, 'precio_venta' => '1.0000',
            'habilitada_compra' => 1, 'habilitada_venta' => 1, 'id_producto' => $producto, 'es_unidad_base' => 1]);

        return $producto;
    }

    private function posicionPanel(): int
    {
        $estante = DB::table('estante')->insertGetId(['codigo' => 'E1', 'ubicacion' => 'Mostrador']);
        $fila = DB::table('fila')->insertGetId(['codigo' => 'F1', 'id_estante' => $estante]);

        return DB::table('posicion')->insertGetId(['codigo' => 'P1', 'id_fila' => $fila]);
    }

    private function lotePanel(int $producto, int $posicion, string $codigo, ?string $vencimiento, int $cantidad, string $estado = 'ACTIVO'): void
    {
        DB::table('lote')->insert(['codigo_lote' => $codigo, 'fecha_vencimiento' => $vencimiento, 'cantidad_disponible' => $cantidad,
            'cantidad_inicial' => max($cantidad, 1), 'estado' => $estado, 'id_posicion' => $posicion, 'id_producto' => $producto]);
    }
}
