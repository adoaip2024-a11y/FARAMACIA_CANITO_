<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Producto;
use App\Models\Venta;
use App\Services\ImporteCompraService;
use App\Services\InventarioMatrizService;
use App\Services\VentaConfirmacionService;
use App\Support\CanitoFase8Database;
use Database\Seeders\TipoPagoSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CanitoFase8PersistenceTest extends TestCase
{
    private static ?CanitoFase8Database $authorized = null;

    private CanitoFase8Database $context;

    private array $initial = [];

    private array $products = [];

    private array $units = [];

    private array $lots = [];

    private array $policy = [];

    private array $sales = [];

    private array $mixed = [];

    private int $client;

    public static function authorize(CanitoFase8Database $context): void
    {
        self::$authorized = $context;
    }

    public function test_sales_only_in_a_new_authorized_database(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('Solo el ejecutor privado autoriza la nueva base desechable de 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        $this->assertFalse(app()->runningUnitTests());
        $this->initial = $this->context->targetSnapshot();
        $this->assertSame(257, $this->initial['records']);
        foreach ([
            'fixtures_aislados_y_catalogos_de_pago' => 'fixtures', 'recepcion_completa_integrada' => 'purchaseStock',
            'cliente_no_registrado_unico_concurrente' => 'concurrentClient', 'venta_efectivo' => 'cash', 'venta_qr_cliente_registrado' => 'qr',
            'pago_mixto_aperturas_y_trazabilidad' => 'mixed', 'ampolla_caja_factor_uno_y_reserva' => 'ampoules', 'frascos_completos' => 'bottles',
            'fefo_con_varios_lotes' => 'fefo', 'rechazo_vencidos' => 'expired', 'rechazo_stock_insuficiente' => 'insufficient',
            'rechazo_pagos_incompletos_y_credito' => 'invalidPayments', 'precios_servidor_y_reintento_historico' => 'prices',
            'presentaciones_deshabilitadas' => 'commercialGates', 'atomicidad_despues_de_aperturas_y_pagos' => 'atomicity',
            'concurrencia_mismo_comprobante' => 'concurrentDuplicate', 'concurrencia_sin_sobreventa' => 'concurrentStock',
            'idempotencia_carrito_y_pago_mixto' => 'idempotency', 'pantallas_busquedas_y_seguridad' => 'screens', 'integridad_fisica_y_financiera' => 'integrity',
        ] as $name => $method) {
            $this->context->report['active_case'] = $name;
            try {
                $this->{$method}();
                $this->context->report['cases'][] = ['case' => $name, 'status' => 'PASSED'];
            } catch (Throwable $error) {
                $this->context->report['cases'][] = ['case' => $name, 'status' => 'FAILED'];
                $this->context->report['failure'] = ['class' => $error::class, 'code' => (string) $error->getCode(),
                    'assertion' => $error instanceof AssertionFailedError ? substr($error->getMessage(), 0, 1800) : null];
                throw $error;
            }
        }
        $this->context->report['status'] = 'PASSED';
    }

    private function fixtures(): void
    {
        $this->assertSame(200, $this->http('GET', '/login', [], null)->getStatusCode());
        app(TipoPagoSeeder::class)->run();
        $this->assertSame(2, $this->db()->table('tipo_pago')->count());
        $this->client = $this->db()->table('cliente')->insertGetId(['nombre' => $this->fixtureName('CLIENTE'), 'apellido' => 'Registrado',
            'ci' => $this->fixtureName('CI'), 'telefono' => null, 'direccion' => null], 'id_cliente');
        $template = $this->db()->table('producto')->orderBy('id_producto')->first();
        $category = $this->db()->table('categoria')->where('estado', 'ACTIVO')->value('id_categoria');
        $forms = [];
        foreach (['tableta', 'solucion_inyectable', 'jarabe'] as $form) {
            $forms[$form] = $this->db()->table('forma_farmaceutica')->insertGetId(['nombre' => $this->fixtureName($form), 'descripcion' => 'Fixture explícito fase 8'], 'id_forma_farmaceutica');
        }
        $rules = [];
        foreach (['a' => ['tableta', 'tableta', '0.75'], 'b' => ['tableta', 'tableta', '0.75'], 'c' => ['solucion_inyectable', 'ampolla', '1'],
            'd' => ['jarabe', 'frasco', '3'], 'e' => ['tableta', 'tableta', '1'], 'f' => ['tableta', 'tableta', '1']] as $key => [$form, $container, $price]) {
            $data = ['nombre' => $this->fixtureName('PRODUCTO-'.$key), 'concentracion' => '500 mg', 'contenido' => 'Envase completo', 'descripcion' => 'Fixture sintético fase 8',
                'estado' => 'ACTIVO', 'stock_minimo' => '0', 'requiere_vencimiento' => '1', 'id_categoria' => (string) $category,
                'id_forma_farmaceutica' => (string) $forms[$form], 'id_medida' => (string) $template->id_medida,
                'base' => ['nombre' => $this->fixtureName('BASE-'.$key), 'sigla' => 'F8', 'descripcion' => null, 'cod_barra' => null]];
            $this->assertSame(302, $this->http('POST', '/catalogo/productos', $data)->getStatusCode());
            $id = (int) $this->db()->table('producto')->where('nombre', $data['nombre'])->value('id_producto');
            $base = (int) $this->db()->table('unidad_comercial')->where('id_producto', $id)->value('id_unidad_comercial');
            $this->products[$key] = $id;
            $this->units[$key] = ['base' => $base];
            $rules[$id] = ['id_forma_farmaceutica' => $forms[$form], 'id_unidad_base' => $base, 'tipo_envase_primario' => $container, 'presentaciones' => []];
            $this->unitRule($rules[$id], $base, '1', null, $price);
            if ($key === 'b') {
                $blister = $this->additional($key, 'BLISTER', '10', $base, '5.5');
                $box = $this->additional($key, 'CAJA', '100', $blister, '50');
                $this->unitRule($rules[$id], $blister, '10', $base, '5.5');
                $this->unitRule($rules[$id], $box, '100', $blister, '50', true);
            } elseif (in_array($key, ['c', 'd'], true)) {
                $factor = $key === 'c' ? '1' : '12';
                $priceBox = $key === 'c' ? '2' : '30';
                $box = $this->additional($key, 'CAJA', $factor, $base, $priceBox);
                $this->unitRule($rules[$id], $box, $factor, $base, $priceBox);
            }
        }
        $this->policy = ['version' => '0.0.1', 'entornos' => [['host' => '127.0.0.1', 'port' => 3317, 'server_id' => 3317,
            'database' => $this->context->database(), 'productos' => $rules]]];
        config(['presentaciones' => $this->policy]);
        $this->lot('a', 'A_ANTIGUO', '2031-12-31', [$this->units['a']['base'] => '5']);
        $this->lot('a', 'A_PROXIMO', '2030-12-31', [$this->units['a']['base'] => '7']);
        $this->lot('c', 'C_CAJA', '2030-12-31', [$this->units['c']['CAJA'] => '1']);
        $this->lot('c', 'C_SUELTA', '2031-12-31', [$this->units['c']['base'] => '1']);
        $this->lot('d', 'D', '2030-12-31', [$this->units['d']['CAJA'] => '3']);
        $this->lot('e', 'E_VENCIDO', '2020-12-31', [$this->units['e']['base'] => '5']);
        $this->lot('f', 'F', '2030-12-31', [$this->units['f']['base'] => '5']);
        $this->context->report['synthetic_policy'] = ['product_ids' => $this->products, 'unit_ids' => $this->units, 'scope' => 'Solo fixtures nuevos de esta base desechable.'];
    }

    private function unitRule(array &$rule, int $id, string $factor, ?int $destination, string $price, bool $purchase = false): void
    {
        $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $id)->update(['estado' => 'ACTIVO', 'habilitada_venta' => 1, 'habilitada_compra' => $purchase ? 1 : 0, 'precio_venta' => $price]);
        $rule['presentaciones'][$id] = ['operaciones' => $purchase ? ['compra', 'venta'] : ['venta'], 'permite_fraccionamiento' => $destination !== null, 'factor_conversion_base' => $factor, 'id_unidad_fraccionamiento' => $destination];
    }

    private function additional(string $key, string $label, string $factor, int $destination, string $price): int
    {
        $name = $this->fixtureName($label.'-'.$key);
        $this->assertSame(302, $this->http('POST', '/catalogo/productos/'.$this->products[$key].'/presentaciones', ['nombre' => $name, 'sigla' => 'F8', 'descripcion' => null,
            'cod_barra' => null, 'factor_conversion_base' => $factor, 'id_unidad_fraccionamiento' => (string) $destination, 'precio_venta' => $price])->getStatusCode());
        $id = (int) $this->db()->table('unidad_comercial')->where('nombre', $name)->value('id_unidad_comercial');
        $this->units[$key][$label] = $id;

        return $id;
    }

    private function lot(string $key, string $label, string $expiry, array $quantities): void
    {
        $lines = [];
        foreach ($quantities as $id => $quantity) {
            $lines[] = ['id_unidad_comercial' => (string) $id, 'cantidad' => $quantity];
        }
        $this->assertSame(302, $this->http('POST', '/inventario/productos/'.$this->products[$key].'/lotes', ['clave_operacion' => $this->fixtureName('INICIAL-'.$label),
            'codigo_lote' => $this->fixtureName($label), 'fecha_fabricacion' => null, 'fecha_vencimiento' => $expiry, 'id_posicion' => (string) $this->db()->table('posicion')->value('id_posicion'),
            'observacion' => null, 'presentaciones' => $lines])->getStatusCode());
        $this->lots[$label] = (int) $this->db()->table('lote')->where('codigo_lote', $this->fixtureName($label))->value('id_lote');
    }

    private function purchaseStock(): void
    {
        $data = ['fecha' => '2026-11-28', 'nro_documento' => $this->fixtureName('COMPRA'), 'id_proveedor' => (string) $this->db()->table('proveedor')->value('id_proveedor'),
            'detalles' => [['id_unidad_comercial' => (string) $this->units['b']['CAJA'], 'cantidad' => '3', 'costo_unitario' => '10']]];
        $this->assertSame(302, $this->http('POST', '/compras', $data)->getStatusCode());
        $purchase = Compra::where('nro_documento', $data['nro_documento'])->sole();
        $this->assertSame(302, $this->http('POST', '/compras/'.$purchase->getKey().'/recepcion', ['detalles' => [['id_detalle_compra' => (string) $purchase->detalles->sole()->getKey(),
            'lotes' => [['codigo_lote' => $this->fixtureName('B_COMPRA'), 'cantidad' => '3', 'fecha_fabricacion' => '2026-01-01', 'fecha_vencimiento' => '2030-12-31',
                'id_posicion' => (string) $this->db()->table('posicion')->value('id_posicion')]]]]])->getStatusCode());
        $this->lots['B_COMPRA'] = (int) $this->db()->table('lote')->where('codigo_lote', $this->fixtureName('B_COMPRA'))->value('id_lote');
        $this->assertSame('300', $this->db()->table('lote')->where('id_lote', $this->lots['B_COMPRA'])->value('cantidad_disponible'));
    }

    private function concurrentClient(): void
    {
        $this->assertSame(1, $this->db()->table('cliente')->count());
        $results = $this->concurrent([$this->payload('CLIENTE_A', [['a', 'base', '1']]), $this->payload('CLIENTE_B', [['a', 'base', '1']])]);
        $this->assertSame([302, 302], array_column($results, 'http_status'));
        $this->assertSame(2, $this->db()->table('cliente')->count());
        $this->assertSame(1, $this->db()->table('cliente')->where('nombre', 'Cliente no registrado')->count());
        $this->context->report['concurrency_client'] = $results;
    }

    private function cash(): void
    {
        $this->sales['cash'] = $this->confirm($this->payload('EFECTIVO', [['a', 'base', '1']]));
        $v = Venta::findOrFail($this->sales['cash']);
        $this->assertSame('Cliente no registrado', $v->cliente->nombre);
        $this->assertSame('0.7500', $v->pagos->sole()->monto);
        $this->assertSame('EFECTIVO', $v->pagos->sole()->tipoPago->nombre);
    }

    private function qr(): void
    {
        $data = $this->payload('QR', [['a', 'base', '1']], [['medio' => 'QR', 'monto' => '0.75', 'referencia_pago' => 'SINTETICO-QR']]);
        $data['id_cliente'] = (string) $this->client;
        $id = $this->confirm($data);
        $this->assertSame((string) $this->client, Venta::findOrFail($id)->id_cliente);
        $this->assertSame('QR', Venta::findOrFail($id)->pagos->sole()->tipoPago->nombre);
    }

    private function mixed(): void
    {
        $this->mixed = $this->payload('MIXTO', [['b', 'BLISTER', '1'], ['b', 'base', '3']], [['medio' => 'EFECTIVO', 'monto' => '2.5'], ['medio' => 'QR', 'monto' => '5.25', 'referencia_pago' => 'MIXTO']]);
        $id = $this->confirm($this->mixed);
        $this->sales['mixed'] = $id;
        $this->assertSame('7.7500', Venta::findOrFail($id)->monto_total);
        $this->assertCount(2, Venta::findOrFail($id)->pagos);
        $moves = $this->db()->table('movimiento_presentacion')->where('id_venta', $id)->get();
        $this->assertCount(2, $moves->where('tipo', 'APERTURA'));
        $this->assertCount(1, $moves->where('tipo', 'VENTA'));
        foreach ($moves->where('tipo', 'APERTURA') as $move) {
            $rows = $this->db()->table('detalle_movimiento_presentacion')->where('id_movimiento_presentacion', $move->id_movimiento_presentacion)->get();
            $this->assertCount(2, $rows);
            $this->assertCount(1, $rows->filter(static fn (object $r): bool => str_starts_with($r->cantidad, '-')));
        }
        $this->assertStock('B_COMPRA', 'b', ['CAJA' => '2', 'BLISTER' => '8', 'base' => '7'], '287');
        $this->assertSame(['10', '3'], Venta::findOrFail($id)->detalles->sortByDesc(static fn ($d): int => (int) $d->unidadComercial->factor_conversion_base)->map(static fn ($d): string => $d->asignacionesLote->sole()->cantidad)->values()->all());
    }

    private function ampoules(): void
    {
        $id = $this->confirm($this->payload('AMPOLLAS', [['c', 'base', '1'], ['c', 'CAJA', '1']]));
        $this->assertSame('3.0000', Venta::findOrFail($id)->monto_total);
        $this->assertSame(0, $this->db()->table('movimiento_presentacion')->where('id_venta', $id)->where('tipo', 'APERTURA')->count());
        $this->assertStock('C_CAJA', 'c', ['CAJA' => '0', 'base' => '0'], '0');
        $this->assertStock('C_SUELTA', 'c', ['CAJA' => '0', 'base' => '0'], '0');
    }

    private function bottles(): void
    {
        $this->confirm($this->payload('FRASCOS', [['d', 'base', '2']]));
        $this->assertStock('D', 'd', ['CAJA' => '2', 'base' => '10'], '34');
        $data = $this->payload('FRACCION', [['d', 'base', '1']]);
        $data['detalles'][0]['cantidad'] = '0.5';
        $this->rejected($data);
    }

    private function fefo(): void
    {
        $id = $this->confirm($this->payload('FEFO', [['a', 'base', '4']]));
        $alloc = Venta::findOrFail($id)->detalles->sole()->asignacionesLote->pluck('cantidad', 'id_lote')->all();
        $this->assertSame('3', $alloc[$this->lots['A_PROXIMO']]);
        $this->assertSame('1', $alloc[$this->lots['A_ANTIGUO']]);
        $this->assertGreaterThan($this->lots['A_ANTIGUO'], $this->lots['A_PROXIMO']);
        $this->assertStock('A_PROXIMO', 'a', ['base' => '0'], '0');
        $this->assertStock('A_ANTIGUO', 'a', ['base' => '4'], '4');
    }

    private function expired(): void
    {
        $this->rejected($this->payload('VENCIDO', [['e', 'base', '1']]));
    }

    private function insufficient(): void
    {
        $this->rejected($this->payload('INSUFICIENTE', [['a', 'base', '999']]));
    }

    private function invalidPayments(): void
    {
        foreach ([[['medio' => 'EFECTIVO', 'monto' => '0.5']], [['medio' => 'QR', 'monto' => '1']], [['medio' => 'EFECTIVO', 'monto' => '0']], [['medio' => 'CREDITO', 'monto' => '0.75']],
            [['medio' => 'EFECTIVO', 'monto' => '0.25'], ['medio' => 'EFECTIVO', 'monto' => '0.5']]] as $i => $payments) {
            $this->rejected($this->payload('PAGO_INVALIDO_'.$i, [['a', 'base', '1']], $payments));
        }
    }

    private function prices(): void
    {
        $data = $this->payload('PRECIO', [['a', 'base', '1']]);
        $data['detalles'][0]['precio_esperado'] = '0.01';
        $this->rejected($data);
        $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $this->units['b']['base'])->update(['precio_venta' => '2']);
        $before = $this->context->targetSnapshot();
        $this->assertSame(302, $this->http('POST', '/ventas', $this->mixed)->getStatusCode());
        $this->unchanged($before);
        $data = $this->payload('PRECIO_CAMBIO', [['b', 'base', '1']]);
        $data['detalles'][0]['precio_esperado'] = '0.75';
        $this->rejected($data);
        $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $this->units['b']['base'])->update(['precio_venta' => '0.75']);
    }

    private function commercialGates(): void
    {
        foreach ([['habilitada_venta' => 0], ['estado' => 'INACTIVO']] as $change) {
            $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $this->units['a']['base'])->update($change);
            $this->rejected($this->payload('DESHABILITADA', [['a', 'base', '1']]));
            $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $this->units['a']['base'])->update(['estado' => 'ACTIVO', 'habilitada_venta' => 1]);
        }
        config(['presentaciones.entornos.0.productos.'.$this->products['a'].'.presentaciones' => []]);
        $this->rejected($this->payload('SIN_POLITICA', [['a', 'base', '1']]));
        config(['presentaciones' => $this->policy]);
    }

    private function atomicity(): void
    {
        $data = $this->payload('ATOMICIDAD', [['b', 'base', '10']]);
        $before = $this->context->targetSnapshot();
        $armed = true;
        $this->db()->listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into `detalle_pago`')) {
                $armed = false;
                throw new RuntimeException('FALLO_SINTETICO_PAGO_F8');
            }
        });
        $this->assertSame(500, $this->http('POST', '/ventas', $data)->getStatusCode());
        $this->assertFalse($armed);
        $this->assertFalse($this->db()->getPdo()->inTransaction());
        $this->unchanged($before);
        $this->assertSame(0, $this->db()->table('venta')->where('nro_comprobante', $data['nro_comprobante'])->count());
    }

    private function concurrentDuplicate(): void
    {
        $data = $this->payload('CONCURRENTE_DUP', [['b', 'base', '1']]);
        $before = $this->db()->table('venta')->count();
        $results = $this->concurrent([$data, $data]);
        $this->assertSame([302, 302], array_column($results, 'http_status'));
        $this->assertSame($results[0]['location'], $results[1]['location']);
        $this->assertSame($before + 1, $this->db()->table('venta')->count());
        $id = $this->db()->table('venta')->where('nro_comprobante', $data['nro_comprobante'])->value('id_venta');
        $this->assertSame(1, $this->db()->table('movimiento_presentacion')->where('id_venta', $id)->where('tipo', 'VENTA')->count());
        $this->assertSame(1, $this->db()->table('detalle_pago')->where('id_venta', $id)->count());
        $this->context->report['concurrency_duplicate'] = $results;
    }

    private function concurrentStock(): void
    {
        $results = $this->concurrent([$this->payload('STOCK_A', [['f', 'base', '4']]), $this->payload('STOCK_B', [['f', 'base', '4']])]);
        $statuses = array_column($results, 'http_status');
        sort($statuses);
        $this->assertSame([302, 422], $statuses);
        $this->assertStock('F', 'f', ['base' => '1'], '1');
        $this->context->report['concurrency_stock'] = $results;
    }

    private function idempotency(): void
    {
        $data = $this->mixed;
        $data['detalles'] = array_reverse($data['detalles']);
        $data['pagos'] = array_reverse($data['pagos']);
        $before = $this->context->targetSnapshot();
        $this->assertSame(302, $this->http('POST', '/ventas', $data)->getStatusCode());
        $this->unchanged($before);
        $data['pagos'][0]['referencia_pago'] = 'DIFERENTE';
        $this->rejected($data);
    }

    private function screens(): void
    {
        foreach (['/ventas', '/ventas/nueva', '/ventas/'.$this->sales['mixed'], '/ventas/presentaciones?buscar='.urlencode($this->fixtureName('PRODUCTO-b')),
            '/ventas/clientes?buscar='.urlencode($this->fixtureName('CLIENTE')), '/ventas?estado=CONFIRMADA'] as $path) {
            $this->assertSame(200, $this->http('GET', $path)->getStatusCode());
        }
        $this->assertCount(3, json_decode($this->http('GET', '/ventas/presentaciones?buscar='.urlencode($this->fixtureName('PRODUCTO-b')))->getContent(), true)['data']);
        $this->assertCount(1, json_decode($this->http('GET', '/ventas/clientes?buscar='.urlencode($this->fixtureName('CLIENTE')))->getContent(), true)['data']);
        $this->assertSame(401, $this->http('GET', '/ventas', [], null)->getStatusCode());
        $this->assertSame(403, $this->http('GET', '/ventas', [], 2)->getStatusCode());
        $this->assertSame(419, $this->http('POST', '/ventas', $this->payload('CSRF', [['a', 'base', '1']]), 1, false)->getStatusCode());
    }

    private function integrity(): void
    {
        $snapshot = $this->context->targetSnapshot();
        $this->assertCount(37, $snapshot['tables']);
        $this->assertSame(41, $snapshot['migrations']);
        $fk = 0;
        $uq = 0;
        $pk = 0;
        $checks = 0;
        foreach ($snapshot['tables'] as $table => $meta) {
            $this->assertSame($this->initial['tables'][$table]['structure_sha256'], $meta['structure_sha256'], $table);
            $fk += count($meta['structure']['references']);
            $checks += count($meta['structure']['checks']);
            $indexes = array_unique(array_column(array_filter($meta['structure']['indexes'], static fn (array $r): bool => (string) $r['NON_UNIQUE'] === '0'), 'INDEX_NAME'));
            $pk += in_array('PRIMARY', $indexes, true) ? 1 : 0;
            $uq += count(array_diff($indexes, ['PRIMARY']));
        }
        $this->assertSame([37, 42, 27, 118], [$pk, $fk, $uq, $checks]);
        foreach ($this->products as $id) {
            app(InventarioMatrizService::class)->verificarCompleta(Producto::findOrFail($id));
        }
        $sales = Venta::where('nro_comprobante', 'like', $this->fixtureName('').'%')->get();
        foreach ($sales as $sale) {
            $this->assertSame('CONFIRMADA', $sale->estado);
            app(VentaConfirmacionService::class)->cuadrar($sale);
        }
        $this->assertSame(0, $this->db()->table('venta')->where('estado', 'BORRADOR')->count());
        $this->assertSame($this->initial['tables']['nota_egreso']['rows_sha256'], $snapshot['tables']['nota_egreso']['rows_sha256']);
        $this->assertSame(1, $this->db()->table('cliente')->where('nombre', 'Cliente no registrado')->count());
        $this->context->report['sale_count'] = $sales->count();
        $this->context->report['final_counts'] = ['tables' => 37, 'migrations' => 41, 'records' => $snapshot['records'], 'pk' => $pk, 'fk' => $fk, 'unique' => $uq, 'check' => $checks];
        $this->context->report['check_table'] = $this->context->checkTargetTables();
        $this->context->report['fefo'] = 'Vencimiento ascendente; sin vencimiento al final; desempate recepción e id_lote numérico.';
    }

    private function payload(string $label, array $lines, ?array $payments = null): array
    {
        $details = [];
        $subtotals = [];
        foreach ($lines as [$product, $unit, $quantity]) {
            $id = $this->units[$product][$unit];
            $price = $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $id)->value('precio_venta');
            $details[] = ['id_unidad_comercial' => (string) $id, 'cantidad' => $quantity, 'precio_esperado' => $price];
            $subtotals[] = app(ImporteCompraService::class)->subtotal($quantity, $price);
        }

        return ['nro_comprobante' => $this->fixtureName($label), 'id_cliente' => null, 'detalles' => $details, 'pagos' => $payments ?? [['medio' => 'EFECTIVO', 'monto' => app(ImporteCompraService::class)->total($subtotals)]]];
    }

    private function confirm(array $data): int
    {
        $this->assertSame(302, $this->http('POST', '/ventas', $data)->getStatusCode());

        return (int) $this->db()->table('venta')->where('nro_comprobante', $data['nro_comprobante'])->sole()->id_venta;
    }

    private function rejected(array $data): void
    {
        $before = $this->context->targetSnapshot();
        $this->assertSame(422, $this->http('POST', '/ventas', $data)->getStatusCode());
        $this->unchanged($before);
    }

    private function unchanged(array $before): void
    {
        $after = $this->context->targetSnapshot();
        foreach ($before['tables'] as $table => $meta) {
            $this->assertSame($meta['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
            $this->assertSame($meta['structure_sha256'], $after['tables'][$table]['structure_sha256'], $table);
        }
    }

    private function assertStock(string $lot, string $product, array $stock, string $total): void
    {
        foreach ($stock as $unit => $quantity) {
            $this->assertSame($quantity, $this->db()->table('existencia_presentacion')->where('id_lote', $this->lots[$lot])->where('id_unidad_comercial', $this->units[$product][$unit])->value('cantidad'));
        }
        $this->assertSame($total, $this->db()->table('lote')->where('id_lote', $this->lots[$lot])->value('cantidad_disponible'));
    }

    private function concurrent(array $payloads): array
    {
        $results = $this->context->concurrent('update', array_map(fn (array $p): array => ['attributes' => $p, 'policy' => $this->policy], $payloads));
        $this->assertCount(2, array_unique(array_column($results, 'connection_id')));
        $waits = [];
        foreach ($results as $result) {
            $this->assertSame(1, $result['read_only']);
            $this->assertSame($this->context->database(), $result['database']);
            $this->assertCount(1, $result['lock_trace']);
            $this->assertSame(1, $result['lock_trace'][0]['transaction_level']);
            $waits[] = $result['lock_trace'][0]['wait_ms'];
        }
        $this->assertGreaterThanOrEqual(50, max($waits));

        return $results;
    }

    private function fixtureName(string $suffix): string
    {
        return 'F8-'.$this->context->nonce().'-'.$suffix;
    }

    private function db(): MySqlConnection
    {
        return $this->context->connection();
    }

    private function http(string $method, string $path, array $data = [], ?int $actor = 1, bool $csrf = true): Response
    {
        $response = $this->context->request($method, $path, $data, $actor, $csrf);
        $this->context->report['http'][] = ['case' => $this->context->report['active_case'], 'method' => $method, 'path' => $path, 'status' => $response->getStatusCode()];

        return $response;
    }
}
