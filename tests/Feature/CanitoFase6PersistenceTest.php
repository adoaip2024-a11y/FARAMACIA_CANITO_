<?php

namespace Tests\Feature;

use App\Models\ExistenciaPresentacion;
use App\Models\Producto;
use App\Models\User;
use App\Services\InventarioMatrizService;
use App\Services\InventarioMovimientoService;
use App\Support\CanitoFase6Database;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CanitoFase6PersistenceTest extends TestCase
{
    private static ?CanitoFase6Database $authorized = null;

    private CanitoFase6Database $context;

    private array $initial = [];

    private array $fixtures = [];

    private array $lots = [];

    private array $units = [];

    public static function authorize(CanitoFase6Database $context): void
    {
        self::$authorized = $context;
    }

    public function test_real_inventory_requires_a_new_explicitly_authorized_disposable_database(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('El ejecutor privado debe autorizar una base nueva de fase 6 exclusivamente en 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        $this->assertFalse(app()->runningUnitTests(), 'CSRF permanece activo.');
        $this->initial = $this->context->targetSnapshot();
        $this->assertSame(111, $this->initial['records']);
        try {
            foreach ([
                'productos_y_presentaciones_sinteticas' => 'fixtures',
                'lote_inicial_y_matriz_completa' => 'initialLot',
                'inventario_inicial_con_presentaciones_mixtas' => 'mixedLot',
                'presentacion_nueva_matriz_cero_sin_recontabilizar' => 'newPresentation',
                'aperturas_documentadas_y_conservacion' => 'openings',
                'fifo_por_recepcion_no_por_vencimiento' => 'fifo',
                'entradas_salidas_e_idempotencia' => 'adjustments',
                'rechazo_stock_negativo_y_producto_ajeno' => 'invalidMovements',
                'atomicidad_lote_documento_y_saldos' => 'atomicity',
                'atomicidad_presentacion_y_matriz' => 'matrixAtomicity',
                'proteccion_historial_y_unidad_base' => 'history',
                'concurrencia_de_presentaciones_y_matriz' => 'concurrentMatrix',
                'concurrencia_de_reintentos_y_stock' => 'concurrentStock',
                'pantallas_filtros_y_seguridad' => 'screens',
                'integridad_final_y_check_table' => 'integrity',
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
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function fixtures(): void
    {
        $db = $this->context->connection();
        $this->assertSame(200, $this->http('GET', '/login', [], null)->getStatusCode());
        $template = $db->table('producto')->orderBy('id_producto')->first();
        $category = $db->table('categoria')->where('estado', 'ACTIVO')->orderBy('id_categoria')->value('id_categoria');
        foreach (['a', 'b'] as $key) {
            $name = $this->fixtureName('PRODUCTO-'.$key);
            $payload = ['nombre' => $name, 'concentracion' => '500 mg', 'contenido' => 'Envase de prueba completo',
                'descripcion' => 'Fixture desechable F6', 'estado' => 'ACTIVO', 'stock_minimo' => '0', 'requiere_vencimiento' => '1',
                'id_categoria' => (string) $category, 'id_forma_farmaceutica' => (string) $template->id_forma_farmaceutica,
                'id_medida' => (string) $template->id_medida,
                'base' => ['nombre' => $this->fixtureName('BASE-'.$key), 'sigla' => 'F6', 'descripcion' => null, 'cod_barra' => null]];
            $this->assertSame(302, $this->http('POST', '/catalogo/productos', $payload)->getStatusCode());
            $product = $db->table('producto')->where('nombre', $name)->sole();
            $base = $db->table('unidad_comercial')->where('id_producto', $product->id_producto)->sole();
            $this->fixtures[$key] = ['product' => (int) $product->id_producto, 'base' => (int) $base->id_unidad_comercial];
        }
        $this->units['blister'] = $this->createUnit('BLISTER', '10', $this->fixtures['a']['base']);
        $this->units['box'] = $this->createUnit('CAJA', '100', $this->units['blister']);
        $this->context->report['fixtures'] = $this->fixtures;
    }

    private function initialLot(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
        $this->lots['a1'] = $this->createLot('a', 'A1', [$this->units['box'] => '3'], '2030-12-31');
        $this->assertLot('a1', '300', '300', 'ACTIVO');
        $this->assertMatrix('a');
        $this->assertSame('3', $this->stock('a1', $this->units['box']));
        $this->assertSame('0', $this->stock('a1', $this->fixtures['a']['base']));
        $db = $this->context->connection();
        $lot = $db->table('lote')->where('id_lote', $this->lots['a1'])->sole();
        $this->assertNull($lot->id_detalle_compra);
        $notes = $db->table('detalle_ingreso as d')->join('nota_ingreso as n', 'n.id_ingreso', '=', 'd.id_ingreso')
            ->where('d.id_lote', $lot->id_lote)->get(['n.estado', 'n.motivo', 'd.cantidad']);
        $this->assertCount(1, $notes);
        $this->assertSame(['CONFIRMADA', 'INVENTARIO_INICIAL', '300'], [$notes[0]->estado, $notes[0]->motivo, $notes[0]->cantidad]);
    }

    private function mixedLot(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-28T10:00:00Z'));
        $this->lots['a2'] = $this->createLot('a', 'A2', [$this->units['blister'] => '2', $this->fixtures['a']['base'] => '5'], '2029-12-31');
        $this->assertLot('a2', '25', '25', 'ACTIVO');
        $this->assertMatrix('a');
        $before = $this->context->targetSnapshot();
        $response = $this->http('POST', $this->path('a', 'salidas-fifo'), $this->movement('SIN_APERTURA', $this->fixtures['a']['base'], '1'));
        $this->assertSame(422, $response->getStatusCode(), 'No debe saltar el lote antiguo con cajas todavía cerradas.');
        $this->assertSame($before, $this->context->targetSnapshot());
    }

    private function newPresentation(): void
    {
        $db = $this->context->connection();
        $before = $db->table('existencia_presentacion')->where('id_producto', $this->fixtures['a']['product'])->orderBy('id_existencia_presentacion')->get()->all();
        $movements = $db->table('movimiento_presentacion')->count();
        $this->units['pair'] = $this->createUnit('DOS_UNIDADES', '2', $this->fixtures['a']['base']);
        foreach (['a1', 'a2'] as $lot) {
            $this->assertSame('0', $this->stock($lot, $this->units['pair']));
        }
        foreach ($before as $row) {
            $this->assertEquals($row, $db->table('existencia_presentacion')->where('id_existencia_presentacion', $row->id_existencia_presentacion)->sole());
        }
        $this->assertSame($movements, $db->table('movimiento_presentacion')->count());
        $this->assertSame(0, app(InventarioMatrizService::class)->inicializar($this->fixtures['a']['product'], User::findOrFail(1)));
        $this->assertMatrix('a');
    }

    private function openings(): void
    {
        $payload = $this->movement('APERTURA_CAJA', $this->units['box'], '1', 'a1');
        $this->assertSame(422, $this->http('POST', $this->path('a', 'aperturas'), $payload)->getStatusCode());
        $product = Producto::findOrFail($this->fixtures['a']['product']);
        $rules = [];
        foreach (['box', 'blister'] as $name) {
            $unit = $product->unidadesComerciales()->findOrFail($this->units[$name]);
            $rules[$unit->getKey()] = ['operaciones' => [], 'permite_fraccionamiento' => true,
                'factor_conversion_base' => (string) $unit->factor_conversion_base, 'id_unidad_fraccionamiento' => (int) $unit->id_unidad_fraccionamiento];
        }
        config(['presentaciones' => ['version' => '0.0.1', 'entornos' => [[
            'host' => '127.0.0.1', 'port' => 3317, 'server_id' => 3317, 'database' => $this->context->database(),
            'productos' => [$product->getKey() => ['id_forma_farmaceutica' => (int) $product->id_forma_farmaceutica,
                'id_unidad_base' => $this->fixtures['a']['base'], 'tipo_envase_primario' => 'tableta', 'presentaciones' => $rules]],
        ]]]]);
        $this->assertSame(302, $this->http('POST', $this->path('a', 'aperturas'), $payload)->getStatusCode());
        $this->assertSame(302, $this->http('POST', $this->path('a', 'aperturas'), $this->movement('APERTURA_BLISTER', $this->units['blister'], '1', 'a1'))->getStatusCode());
        foreach (['box', 'blister'] as $name) {
            $key = $this->fixtureName('APERTURA_'.strtoupper($name === 'box' ? 'CAJA' : 'BLISTER'));
            $m = $this->context->connection()->table('movimiento_presentacion')->where('clave_operacion', $key)->sole();
            $lines = app(InventarioMovimientoService::class)->filas($m);
            $this->assertCount(2, $lines);
            $this->assertCount(1, array_filter($lines, static fn (object $r): bool => str_starts_with($r->cantidad, '-')));
            $this->assertSame([(string) $this->lots['a1']], array_values(array_unique(array_column($lines, 'id_lote'))));
        }
        $this->assertLot('a1', '300', '300', 'ACTIVO');
        $this->assertSame(302, $this->http('POST', $this->path('a', 'salidas-fifo'), $this->movement('SALIDA_BLISTER', $this->units['blister'], '1'))->getStatusCode());
        $this->assertSame(302, $this->http('POST', $this->path('a', 'salidas-fifo'), $this->movement('SALIDA_TRES', $this->fixtures['a']['base'], '3'))->getStatusCode());
        $this->assertSame(['2', '8', '7'], [$this->stock('a1', $this->units['box']), $this->stock('a1', $this->units['blister']), $this->stock('a1', $this->fixtures['a']['base'])]);
        $this->assertLot('a1', '300', '287', 'ACTIVO');
        $this->context->report['physical_example'] = ['closed_boxes' => '2', 'complete_blisters' => '8', 'loose_units' => '7', 'base_units' => '287'];
    }

    private function fifo(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-27T11:00:00Z'));
        $this->lots['b1'] = $this->createLot('b', 'B1', [$this->fixtures['b']['base'] => '5'], '2030-12-31');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-28T11:00:00Z'));
        $this->lots['b2'] = $this->createLot('b', 'B2', [$this->fixtures['b']['base'] => '7'], '2029-12-31');
        $this->assertSame(302, $this->http('POST', $this->path('b', 'salidas-fifo'), $this->movement('FIFO_OCHO', $this->fixtures['b']['base'], '8'))->getStatusCode());
        $this->assertSame('0', $this->stock('b1', $this->fixtures['b']['base']));
        $this->assertSame('4', $this->stock('b2', $this->fixtures['b']['base']));
        $this->lots['expired'] = $this->createLot('b', 'VENCIDO', [$this->fixtures['b']['base'] => '1'], '2020-12-31');
        $this->assertLot('expired', '1', '1', 'BLOQUEADO');
        $this->context->report['fifo'] = ['receipt_order' => [$this->lots['b1'], $this->lots['b2']], 'withdrawal' => '8', 'remaining' => ['0', '4'], 'expired_excluded' => true];
    }

    private function adjustments(): void
    {
        $payload = $this->movement('AJUSTE_MAS_DOS', $this->fixtures['a']['base'], '2', 'a1') + ['operacion' => 'ENTRADA'];
        $response = $this->http('POST', $this->path('a', 'ajustes'), $payload);
        $this->assertSame(302, $response->getStatusCode());
        $snapshot = $this->context->targetSnapshot();
        $repeat = $this->http('POST', $this->path('a', 'ajustes'), $payload);
        $this->assertSame($response->headers->get('Location'), $repeat->headers->get('Location'));
        $this->assertSame($snapshot, $this->context->targetSnapshot());
        $this->assertSame(422, $this->http('POST', $this->path('a', 'ajustes'), array_replace($payload, ['cantidad' => '3']))->getStatusCode());
        $this->assertSame($snapshot, $this->context->targetSnapshot());
        $this->assertLot('a1', '300', '289', 'ACTIVO');
        $this->assertSame(302, $this->http('POST', $this->path('b', 'ajustes'), $this->movement('BAJA_VENCIDO', $this->fixtures['b']['base'], '1', 'expired') + ['operacion' => 'SALIDA'])->getStatusCode());
        $this->assertLot('expired', '1', '0', 'BLOQUEADO');
    }

    private function invalidMovements(): void
    {
        $before = $this->context->targetSnapshot();
        foreach ([
            $this->movement('NEGATIVO', $this->fixtures['a']['base'], '999', 'a1') + ['operacion' => 'SALIDA'],
            $this->movement('OTRO_PRODUCTO', $this->fixtures['b']['base'], '1', 'a1') + ['operacion' => 'ENTRADA'],
            $this->movement('OTRO_LOTE', $this->fixtures['a']['base'], '1', 'b1') + ['operacion' => 'ENTRADA'],
        ] as $payload) {
            $this->assertSame(422, $this->http('POST', $this->path('a', 'ajustes'), $payload)->getStatusCode());
        }
        $after = $this->context->targetSnapshot();
        foreach ($before['tables'] as $table => $meta) {
            $this->assertSame($meta['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
            $this->assertSame($meta['structure_sha256'], $after['tables'][$table]['structure_sha256'], $table);
        }
    }

    private function atomicity(): void
    {
        $db = $this->context->connection();
        $before = $this->context->targetSnapshot();
        $armed = true;
        $db->listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into `detalle_movimiento_presentacion`')) {
                $armed = false;
                throw new RuntimeException('FALLO_SINTETICO_F6');
            }
        });
        $payload = $this->lotPayload('FALLO_ATOMICO', [$this->fixtures['a']['base'] => '1'], '2030-12-31');
        $response = $this->http('POST', $this->path('a', 'lotes'), $payload);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertFalse($armed, 'El fallo debe suceder después de escribir el detalle dentro de la transacción.');
        $this->assertFalse($db->getPdo()->inTransaction());
        $after = $this->context->targetSnapshot();
        foreach ($before['tables'] as $table => $meta) {
            $this->assertSame($meta['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
            $this->assertSame($meta['structure_sha256'], $after['tables'][$table]['structure_sha256'], $table);
        }
    }

    private function matrixAtomicity(): void
    {
        $before = $this->context->targetSnapshot();
        $armed = true;
        $product = $this->fixtures['a']['product'];
        ExistenciaPresentacion::creating(static function (ExistenciaPresentacion $row) use (&$armed, $product): void {
            if ($armed && (string) $row->id_producto === (string) $product) {
                $armed = false;
                throw new RuntimeException('FALLO_MATRIZ_F6');
            }
        });
        $response = $this->http('POST', $this->unitPath(), $this->unitPayload('MATRIZ_FALLA', '3', $this->fixtures['a']['base']));
        $this->assertSame(500, $response->getStatusCode());
        $this->assertFalse($armed);
        $after = $this->context->targetSnapshot();
        foreach ($before['tables'] as $table => $meta) {
            $this->assertSame($meta['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
        }
        $this->assertMatrix('a');
    }

    private function history(): void
    {
        $db = $this->context->connection();
        $row = (array) $db->table('unidad_comercial')->where('id_unidad_comercial', $this->units['box'])->sole();
        $data = array_intersect_key($row, array_flip(['nombre', 'sigla', 'descripcion', 'cod_barra', 'precio_venta', 'factor_conversion_base', 'id_unidad_fraccionamiento', 'estado', 'habilitada_compra', 'habilitada_venta']));
        $data['factor_conversion_base'] = '200';
        $this->assertSame(422, $this->http('PATCH', $this->unitPath().'/'.$this->units['box'], $data)->getStatusCode());
        $this->assertSame($row, (array) $db->table('unidad_comercial')->where('id_unidad_comercial', $this->units['box'])->sole());
        $base = $db->table('unidad_comercial')->where('id_unidad_comercial', $this->fixtures['a']['base'])->sole();
        $this->assertSame('1', $base->es_unidad_base);
        $this->assertSame('1', $base->factor_conversion_base);
        $this->assertNull($base->id_unidad_fraccionamiento);
    }

    private function concurrentMatrix(): void
    {
        $results = $this->context->concurrent('create', [
            ['product' => $this->fixtures['a']['product'], 'attributes' => $this->unitPayload('CONCURRENTE_1', '4', $this->fixtures['a']['base'])],
            ['product' => $this->fixtures['a']['product'], 'attributes' => $this->unitPayload('CONCURRENTE_2', '5', $this->fixtures['a']['base'])],
        ]);
        $this->assertConcurrent($results, [302, 302]);
        $this->assertMatrix('a');
        $this->assertLot('a1', '300', '289', 'ACTIVO');
        $this->assertLot('a2', '25', '25', 'ACTIVO');
        $this->context->report['concurrency_matrix'] = $results;
    }

    private function concurrentStock(): void
    {
        $payload = $this->movement('REINTENTO_CONCURRENTE', $this->fixtures['b']['base'], '1', 'b2') + ['operacion' => 'ENTRADA'];
        $job = ['product' => $this->fixtures['b']['product'], 'action' => 'ajustes', 'attributes' => $payload];
        $results = $this->context->concurrent('update', [$job, $job]);
        $this->assertConcurrent($results, [302, 302]);
        $this->assertSame($results[0]['location'], $results[1]['location']);
        $this->assertSame('5', $this->stock('b2', $this->fixtures['b']['base']));
        $jobs = [];
        foreach (['CARRERA_1', 'CARRERA_2'] as $suffix) {
            $jobs[] = ['product' => $this->fixtures['b']['product'], 'action' => 'salidas-fifo',
                'attributes' => $this->movement($suffix, $this->fixtures['b']['base'], '4')];
        }
        $results = $this->context->concurrent('update', $jobs);
        $this->assertConcurrent($results, [302, 422]);
        $this->assertSame('1', $this->stock('b2', $this->fixtures['b']['base']));
        $this->context->report['concurrency_stock'] = $results;
    }

    private function screens(): void
    {
        $product = $this->fixtures['a']['product'];
        $paths = ['/inventario', '/inventario?buscar='.urlencode($this->fixtureName('PRODUCTO-a')),
            $this->path('a'), $this->path('a', 'lotes/nuevo'), $this->path('a', 'lotes/'.$this->lots['a1']),
            '/inventario/movimientos', '/inventario/movimientos?id_producto='.$product];
        $movement = $this->context->connection()->table('movimiento_presentacion')->where('clave_operacion', $this->fixtureName('AJUSTE_MAS_DOS'))->value('id_movimiento_presentacion');
        $paths[] = '/inventario/movimientos/'.$movement;
        foreach ($paths as $path) {
            $this->assertSame(200, $this->http('GET', $path)->getStatusCode(), $path);
        }
        $this->assertSame(401, $this->http('GET', '/inventario', [], null)->getStatusCode());
        $nonAdmin = $this->context->connection()->table('usuario')->where('id_usuario', '<>', 1)->orderBy('id_usuario')->value('id_usuario');
        $this->assertNotNull($nonAdmin);
        $this->assertSame(403, $this->http('GET', '/inventario', [], (int) $nonAdmin)->getStatusCode());
        $this->assertSame(419, $this->http('POST', $this->path('a', 'matriz'), [], 1, false)->getStatusCode());
    }

    private function integrity(): void
    {
        $after = $this->context->targetSnapshot();
        $this->assertSame(array_keys($this->initial['tables']), array_keys($after['tables']));
        $pk = $fk = $uq = $ck = 0;
        foreach ($this->initial['tables'] as $table => $before) {
            $actual = $after['tables'][$table];
            $this->assertSame($before['structure_sha256'], $actual['structure_sha256'], $table);
            $indexes = $actual['structure']['indexes'];
            $pk += count(array_unique(array_column(array_filter($indexes, static fn (array $i): bool => $i['INDEX_NAME'] === 'PRIMARY'), 'INDEX_NAME')));
            $uq += count(array_unique(array_column(array_filter($indexes, static fn (array $i): bool => $i['INDEX_NAME'] !== 'PRIMARY' && $i['NON_UNIQUE'] === '0'), 'INDEX_NAME')));
            $fk += count($actual['structure']['references']);
            $ck += count($actual['structure']['checks']);
        }
        $this->assertSame([37, 42, 27, 118], [$pk, $fk, $uq, $ck]);
        $this->assertSame(41, $after['migrations']);
        $db = $this->context->connection();
        $this->assertSame([], $db->select('SELECT p.id_producto,COUNT(u.id_unidad_comercial) AS total FROM producto p LEFT JOIN unidad_comercial u ON u.id_producto=p.id_producto AND u.es_unidad_base=1 GROUP BY p.id_producto HAVING total<>1'));
        foreach (array_keys($this->fixtures) as $fixture) {
            $this->assertMatrix($fixture);
            $product = Producto::findOrFail($this->fixtures[$fixture]['product']);
            foreach ($product->lotes()->get() as $lot) {
                $this->assertSame((string) $lot->cantidad_disponible, app(InventarioMatrizService::class)->saldoFisico($lot->existenciasPresentacion()->get(), $product->unidadesComerciales()->get()));
            }
            foreach ($product->unidadesComerciales()->where('es_unidad_base', 0)->get() as $unit) {
                $this->assertSame('INACTIVO', $unit->estado);
                $this->assertFalse($unit->habilitada_compra);
                $this->assertFalse($unit->habilitada_venta);
            }
        }
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->context->report['integrity'] = ['tables' => 37, 'pk' => $pk, 'fk' => $fk, 'unique' => $uq, 'check' => $ck,
            'migrations' => 41, 'records_before' => 111, 'records_after' => $after['records'],
            'matrix_complete' => true, 'balances_reconciled' => true, 'additional_units_inactive_and_disabled' => true,
            'check_table' => $this->context->checkTargetTables()];
    }

    private function assertConcurrent(array $results, array $expected): void
    {
        $statuses = array_column($results, 'http_status');
        sort($statuses);
        sort($expected);
        $this->assertSame($expected, $statuses);
        $this->assertNotSame($results[0]['connection_id'], $results[1]['connection_id']);
        $waits = [];
        foreach ($results as $result) {
            $this->assertSame(1, $result['read_only']);
            $this->assertSame($this->context->database(), $result['database']);
            $this->assertCount(1, $result['lock_trace']);
            $this->assertSame(1, $result['lock_trace'][0]['transaction_level']);
            $waits[] = $result['lock_trace'][0]['wait_ms'];
        }
        $this->assertGreaterThanOrEqual(50, max($waits));
    }

    private function assertMatrix(string $fixture): void
    {
        $db = $this->context->connection();
        $id = $this->fixtures[$fixture]['product'];
        $units = $db->table('unidad_comercial')->where('id_producto', $id)->pluck('id_unidad_comercial')->all();
        foreach ($db->table('lote')->where('id_producto', $id)->pluck('id_lote') as $lot) {
            $actual = $db->table('existencia_presentacion')->where('id_lote', $lot)->pluck('id_unidad_comercial')->all();
            sort($actual);
            $expected = $units;
            sort($expected);
            $this->assertSame($expected, $actual);
        }
    }

    private function assertLot(string $lot, string $initial, string $available, string $state): void
    {
        $row = $this->context->connection()->table('lote')->where('id_lote', $this->lots[$lot])->sole();
        $this->assertSame([$initial, $available, $state], [$row->cantidad_inicial, $row->cantidad_disponible, $row->estado]);
    }

    private function stock(string $lot, int $unit): string
    {
        return $this->context->connection()->table('existencia_presentacion')->where('id_lote', $this->lots[$lot])
            ->where('id_unidad_comercial', $unit)->sole()->cantidad;
    }

    private function createUnit(string $suffix, string $factor, int $destination): int
    {
        $payload = $this->unitPayload($suffix, $factor, $destination);
        $this->assertSame(302, $this->http('POST', $this->unitPath(), $payload)->getStatusCode());

        return (int) $this->context->connection()->table('unidad_comercial')->where('nombre', $payload['nombre'])->sole()->id_unidad_comercial;
    }

    private function unitPayload(string $suffix, string $factor, int $destination): array
    {
        return ['nombre' => $this->fixtureName($suffix), 'sigla' => 'F6', 'descripcion' => null, 'cod_barra' => null,
            'factor_conversion_base' => $factor, 'id_unidad_fraccionamiento' => (string) $destination, 'precio_venta' => null];
    }

    private function createLot(string $fixture, string $suffix, array $quantities, string $expiry): int
    {
        $payload = $this->lotPayload($suffix, $quantities, $expiry);
        $response = $this->http('POST', $this->path($fixture, 'lotes'), $payload);
        $this->assertSame(302, $response->getStatusCode());

        return (int) $this->context->connection()->table('lote')->where('codigo_lote', $payload['codigo_lote'])->sole()->id_lote;
    }

    private function lotPayload(string $suffix, array $quantities, string $expiry): array
    {
        $rows = [];
        foreach ($quantities as $unit => $quantity) {
            $rows[] = ['id_unidad_comercial' => (string) $unit, 'cantidad' => $quantity];
        }

        return ['clave_operacion' => $this->fixtureName('LOTE-'.$suffix), 'codigo_lote' => $this->fixtureName($suffix),
            'fecha_fabricacion' => '2019-01-01', 'fecha_vencimiento' => $expiry, 'id_posicion' => (string) $this->context->connection()->table('posicion')->orderBy('id_posicion')->value('id_posicion'),
            'observacion' => 'Prueba de inventario inicial F6', 'presentaciones' => $rows];
    }

    private function movement(string $suffix, int $unit, string $quantity, ?string $lot = null): array
    {
        $payload = ['clave_operacion' => $this->fixtureName($suffix), 'id_unidad_comercial' => (string) $unit,
            'cantidad' => $quantity, 'motivo' => 'Validación autorizada F6', 'observacion' => null];
        if ($lot !== null) {
            $payload['id_lote'] = (string) $this->lots[$lot];
        }

        return $payload;
    }

    private function fixtureName(string $suffix): string
    {
        return 'F6-'.$this->context->nonce().'-'.$suffix;
    }

    private function path(string $fixture, string $suffix = ''): string
    {
        return '/inventario/productos/'.$this->fixtures[$fixture]['product'].($suffix === '' ? '' : '/'.$suffix);
    }

    private function unitPath(): string
    {
        return '/catalogo/productos/'.$this->fixtures['a']['product'].'/presentaciones';
    }

    private function http(string $method, string $path, array $data = [], ?int $actor = 1, bool $csrf = true): Response
    {
        $response = $this->context->request($method, $path, $data, $actor, $csrf);
        $this->context->report['http'][] = ['case' => $this->context->report['active_case'], 'method' => $method, 'path' => $path, 'status' => $response->getStatusCode()];

        return $response;
    }
}
