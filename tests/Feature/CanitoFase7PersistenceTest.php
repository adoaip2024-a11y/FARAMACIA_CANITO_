<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\CompraRecepcionService;
use App\Services\ConversionPresentacionService;
use App\Services\InventarioMatrizService;
use App\Support\CanitoFase7Database;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CanitoFase7PersistenceTest extends TestCase
{
    private static ?CanitoFase7Database $authorized = null;

    private CanitoFase7Database $context;

    private array $initial = [];

    private array $products = [];

    private array $units = [];

    private array $policy = [];

    private int $supplier;

    private int $purchase;

    private int $initialLot;

    private array $receipt = [];

    public static function authorize(CanitoFase7Database $context): void
    {
        self::$authorized = $context;
    }

    public function test_real_purchases_require_a_new_explicitly_authorized_database(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('Solo el ejecutor privado autoriza una base desechable nueva en 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        $this->assertFalse(app()->runningUnitTests(), 'La protección CSRF debe permanecer activa.');
        $this->initial = $this->context->targetSnapshot();
        $this->assertSame(198, $this->initial['records']);
        foreach ([
            'proveedores_registro_edicion_duplicados' => 'suppliers',
            'presentaciones_sinteticas_y_politica_comercial' => 'fixtures',
            'compra_borrador_subtotales_y_total_exacto' => 'draft',
            'documento_duplicado_por_proveedor' => 'duplicateDocument',
            'rechazo_recepcion_parcial_y_datos_invalidos' => 'invalidReceipt',
            'recepcion_completa_multiproducto_y_multilote' => 'receive',
            'idempotencia_y_rechazo_de_recepcion_diferente' => 'idempotency',
            'presentacion_deshabilitada_antes_de_recibir' => 'disabledUnit',
            'atomicidad_recepcion_y_conservacion_de_borrador' => 'atomicity',
            'concurrencia_recepcion_de_la_misma_compra' => 'concurrentDuplicate',
            'concurrencia_compras_diferentes_mismo_producto' => 'concurrentProducts',
            'consulta_eloquent_pantallas_y_seguridad' => 'screens',
            'integridad_financiera_fisica_y_esquema' => 'integrity',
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

    private function suppliers(): void
    {
        $this->assertSame(200, $this->http('GET', '/login', [], null)->getStatusCode());
        $data = ['nombre' => $this->fixtureName('PROVEEDOR'), 'razon_social' => 'Distribuidora sintética F7', 'nit' => $this->fixtureName('NIT'),
            'telefono' => '70000000', 'correo' => 'laboratorio@example.test', 'direccion' => 'Ubicación sintética'];
        $this->assertSame(302, $this->http('POST', '/compras/proveedores', $data)->getStatusCode());
        $row = $this->db()->table('proveedor')->where('nit', $data['nit'])->sole();
        $this->supplier = (int) $row->id_proveedor;
        $this->assertSame(422, $this->http('POST', '/compras/proveedores', $data)->getStatusCode());
        $data['telefono'] = '71111111';
        $this->assertSame(302, $this->http('PATCH', '/compras/proveedores/'.$this->supplier, $data)->getStatusCode());
        $this->assertSame('71111111', $this->db()->table('proveedor')->where('id_proveedor', $this->supplier)->value('telefono'));
        foreach (['SIN_NIT_1', 'SIN_NIT_2'] as $name) {
            $this->assertSame(302, $this->http('POST', '/compras/proveedores', ['nombre' => $this->fixtureName($name), 'nit' => null])->getStatusCode());
        }
    }

    private function fixtures(): void
    {
        $template = $this->db()->table('producto')->orderBy('id_producto')->first();
        $category = $this->db()->table('categoria')->where('estado', 'ACTIVO')->value('id_categoria');
        $policyProducts = [];
        foreach (['a' => ['tableta', '100'], 'b' => ['frasco', '12']] as $key => [$container, $factor]) {
            $name = $this->fixtureName('PRODUCTO-'.$key);
            $data = ['nombre' => $name, 'concentracion' => '500 mg', 'contenido' => 'Envase primario completo', 'descripcion' => 'Fixture desechable F7',
                'estado' => 'ACTIVO', 'stock_minimo' => '0', 'requiere_vencimiento' => '1', 'id_categoria' => (string) $category,
                'id_forma_farmaceutica' => (string) $template->id_forma_farmaceutica, 'id_medida' => (string) $template->id_medida,
                'base' => ['nombre' => $this->fixtureName('BASE-'.$key), 'sigla' => 'F7', 'descripcion' => null, 'cod_barra' => null]];
            $this->assertSame(302, $this->http('POST', '/catalogo/productos', $data)->getStatusCode());
            $p = $this->db()->table('producto')->where('nombre', $name)->sole();
            $base = $this->db()->table('unidad_comercial')->where('id_producto', $p->id_producto)->sole();
            $this->products[$key] = ['id' => (int) $p->id_producto, 'base' => (int) $base->id_unidad_comercial];
            $unitName = $this->fixtureName('CAJA-'.$key);
            $this->assertSame(302, $this->http('POST', '/catalogo/productos/'.$p->id_producto.'/presentaciones',
                ['nombre' => $unitName, 'sigla' => 'F7', 'descripcion' => null, 'cod_barra' => null, 'factor_conversion_base' => $factor,
                    'id_unidad_fraccionamiento' => (string) $base->id_unidad_comercial, 'precio_venta' => null])->getStatusCode());
            $unit = $this->db()->table('unidad_comercial')->where('nombre', $unitName)->sole();
            $this->units[$key] = (int) $unit->id_unidad_comercial;
            $this->assertSame('INACTIVO', $unit->estado);
            $this->assertSame('0', $unit->habilitada_compra);
            $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $unit->id_unidad_comercial)->update(['estado' => 'ACTIVO', 'habilitada_compra' => 1]);
            $policyProducts[$p->id_producto] = ['id_forma_farmaceutica' => (int) $p->id_forma_farmaceutica, 'id_unidad_base' => (int) $base->id_unidad_comercial,
                'tipo_envase_primario' => $container, 'presentaciones' => [$unit->id_unidad_comercial => ['operaciones' => ['compra'],
                    'permite_fraccionamiento' => true, 'factor_conversion_base' => $factor, 'id_unidad_fraccionamiento' => (int) $base->id_unidad_comercial]]];
        }
        $this->policy = ['version' => '0.0.1', 'entornos' => [['host' => '127.0.0.1', 'port' => 3317, 'server_id' => 3317,
            'database' => $this->context->database(), 'productos' => $policyProducts]]];
        config(['presentaciones' => $this->policy]);
        $this->assertSame(302, $this->http('POST', '/inventario/productos/'.$this->products['a']['id'].'/lotes',
            ['clave_operacion' => $this->fixtureName('INICIAL'), 'codigo_lote' => $this->fixtureName('PREVIO'), 'fecha_fabricacion' => null,
                'fecha_vencimiento' => '2030-12-31', 'id_posicion' => (string) $this->position(), 'observacion' => null,
                'presentaciones' => [['id_unidad_comercial' => (string) $this->products['a']['base'], 'cantidad' => '7']]])->getStatusCode());
        $this->initialLot = (int) $this->db()->table('lote')->where('codigo_lote', $this->fixtureName('PREVIO'))->value('id_lote');
        $this->context->report['synthetic_policy'] = ['product_ids' => array_column($this->products, 'id'), 'purchase_unit_ids' => $this->units,
            'scope' => 'Solo fixtures nuevos de esta base desechable; ninguna habilitación ni política de producción fue modificada.'];
    }

    private function draft(): void
    {
        $before = $this->context->targetSnapshot();
        $this->purchase = $this->createPurchase('PRINCIPAL', [['id_unidad_comercial' => (string) $this->units['a'], 'cantidad' => '3', 'costo_unitario' => '10.1234'],
            ['id_unidad_comercial' => (string) $this->units['b'], 'cantidad' => '2', 'costo_unitario' => '5.5']]);
        $c = Compra::with('detalles')->findOrFail($this->purchase);
        $this->assertSame('BORRADOR', $c->estado);
        $this->assertSame('41.3702', $c->monto_total);
        $this->assertSame(['30.3702', '11.0000'], $c->detalles->pluck('subtotal')->all());
        $this->assertInventoryUnchanged($before, $this->context->targetSnapshot());
        $this->receipt = $this->receiptFor($this->purchase, 'PRINCIPAL', true);
    }

    private function duplicateDocument(): void
    {
        $c = Compra::with('detalles')->findOrFail($this->purchase);
        $before = $this->db()->table('compra')->count();
        $data = ['fecha' => '2026-11-28', 'nro_documento' => $c->nro_documento, 'id_proveedor' => (string) $this->supplier,
            'detalles' => [['id_unidad_comercial' => (string) $this->units['a'], 'cantidad' => '1', 'costo_unitario' => '1']]];
        $this->assertSame(422, $this->http('POST', '/compras', $data)->getStatusCode());
        $this->assertSame($before, $this->db()->table('compra')->count());
        $other = $this->db()->table('proveedor')->where('nombre', $this->fixtureName('SIN_NIT_1'))->value('id_proveedor');
        $data['id_proveedor'] = (string) $other;
        $this->assertSame(302, $this->http('POST', '/compras', $data)->getStatusCode());
    }

    private function invalidReceipt(): void
    {
        $before = $this->context->targetSnapshot();
        $payloads = [];
        $p = $this->receipt;
        array_pop($p['detalles']);
        $payloads[] = $p;
        $p = $this->receipt;
        $p['detalles'][0]['lotes'][0]['cantidad'] = '1';
        $payloads[] = $p;
        $p = $this->receipt;
        $p['detalles'][0]['lotes'][0]['fecha_vencimiento'] = '2020-01-01';
        $payloads[] = $p;
        $p = $this->receipt;
        $p['detalles'][0]['lotes'][0]['fecha_vencimiento'] = null;
        $payloads[] = $p;
        $p = $this->receipt;
        $p['detalles'][0]['id_detalle_compra'] = '18446744073709551615';
        $payloads[] = $p;
        $p = $this->receipt;
        $p['detalles'][0]['lotes'][0]['id_producto'] = (string) $this->products['b']['id'];
        $payloads[] = $p;
        foreach ($payloads as $payload) {
            $this->assertSame(422, $this->http('POST', $this->receiptPath($this->purchase), $payload)->getStatusCode());
            $this->assertRowsAndStructure($before, $this->context->targetSnapshot());
        }
    }

    private function receive(): void
    {
        $before = $this->context->targetSnapshot();
        $this->assertSame(302, $this->http('POST', $this->receiptPath($this->purchase), $this->receipt)->getStatusCode());
        $c = Compra::with(['detalles.lotes', 'detalles.unidadComercial'])->findOrFail($this->purchase);
        $this->assertSame('CONFIRMADA', $c->estado);
        $m = $this->db()->table('movimiento_presentacion')->where('id_compra', $c->getKey())->sole();
        $this->assertSame('COMPRA', $m->tipo);
        $this->assertNull($m->id_ingreso);
        $this->assertNull($m->id_egreso);
        $this->assertSame('COMPRA:'.$c->getKey().':RECEPCION', $m->clave_operacion);
        $this->assertSame(3, $this->db()->table('detalle_movimiento_presentacion')->where('id_movimiento_presentacion', $m->id_movimiento_presentacion)->count());
        foreach ($c->detalles as $d) {
            $sum = '0';
            foreach ($d->lotes as $lot) {
                $this->assertSame((string) $d->unidadComercial->id_producto, (string) $lot->id_producto);
                $this->assertSame('ACTIVO', $lot->estado);
                $this->assertSame((string) $lot->cantidad_inicial, (string) $lot->cantidad_disponible);
                $sum = app(ConversionPresentacionService::class)->sumar($sum, $lot->cantidad_inicial);
            }
            $this->assertSame(app(ConversionPresentacionService::class)->cantidadBase($d->cantidad, $d->unidadComercial->factor_conversion_base), $sum);
        }
        foreach (['nota_ingreso', 'detalle_ingreso'] as $table) {
            $after = $this->context->targetSnapshot();
            $this->assertSame($before['tables'][$table]['rows_sha256'], $after['tables'][$table]['rows_sha256'], 'La compra no genera una segunda nota de ingreso.');
        }
        $this->assertSame('7', $this->db()->table('lote')->where('id_lote', $this->initialLot)->value('cantidad_disponible'));
        $this->context->report['complete_receipt'] = ['purchase' => $this->purchase, 'movement' => (string) $m->id_movimiento_presentacion,
            'details' => 2, 'lots' => 3, 'base_units' => ['300', '24'], 'total' => '41.3702', 'duplicate_ingress_notes' => 0];
    }

    private function idempotency(): void
    {
        $before = $this->context->targetSnapshot();
        $reordered = $this->receipt;
        $reordered['detalles'] = array_reverse($reordered['detalles']);
        foreach ($reordered['detalles'] as &$detail) {
            $detail['lotes'] = array_reverse($detail['lotes']);
        } unset($detail);
        $this->assertSame(302, $this->http('POST', $this->receiptPath($this->purchase), $reordered)->getStatusCode());
        $this->assertRowsAndStructure($before, $this->context->targetSnapshot());
        $changed = $this->receipt;
        $changed['detalles'][0]['lotes'][0]['codigo_lote'] .= '-CAMBIO';
        $this->assertSame(422, $this->http('POST', $this->receiptPath($this->purchase), $changed)->getStatusCode());
        $this->assertRowsAndStructure($before, $this->context->targetSnapshot());
    }

    private function disabledUnit(): void
    {
        $id = $this->createPurchase('DESHABILITADA');
        $payload = $this->receiptFor($id, 'DESHABILITADA');
        $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $this->units['a'])->update(['habilitada_compra' => 0]);
        $before = $this->context->targetSnapshot();
        $this->assertSame(422, $this->http('POST', $this->receiptPath($id), $payload)->getStatusCode());
        $this->assertRowsAndStructure($before, $this->context->targetSnapshot());
        $this->assertSame('BORRADOR', Compra::findOrFail($id)->estado);
        $this->db()->table('unidad_comercial')->where('id_unidad_comercial', $this->units['a'])->update(['habilitada_compra' => 1]);
    }

    private function atomicity(): void
    {
        $id = $this->createPurchase('ATOMICIDAD');
        $payload = $this->receiptFor($id, 'ATOMICIDAD');
        $before = $this->context->targetSnapshot();
        $armed = true;
        $this->db()->listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into `detalle_movimiento_presentacion`')) {
                $armed = false;
                throw new RuntimeException('FALLO_SINTETICO_RECEPCION_F7');
            }
        });
        $this->assertSame(500, $this->http('POST', $this->receiptPath($id), $payload)->getStatusCode());
        $this->assertFalse($armed);
        $this->assertFalse($this->db()->getPdo()->inTransaction());
        $this->assertRowsAndStructure($before, $this->context->targetSnapshot());
        $this->assertSame('BORRADOR', Compra::findOrFail($id)->estado);
    }

    private function concurrentDuplicate(): void
    {
        $id = $this->createPurchase('CONCURRENTE_DUP');
        $job = ['purchase' => $id, 'attributes' => $this->receiptFor($id, 'CONCURRENTE_DUP'), 'policy' => $this->policy];
        $before = $this->db()->table('movimiento_presentacion')->count();
        $results = $this->context->concurrent('update', [$job, $job]);
        $this->assertConcurrent($results, true);
        $this->assertSame($before + 1, $this->db()->table('movimiento_presentacion')->count());
        $this->assertSame(1, $this->db()->table('lote')->whereIn('id_detalle_compra', Compra::findOrFail($id)->detalles()->pluck('id_detalle_compra'))->count());
        $this->context->report['concurrency_duplicate_receipt'] = $results;
    }

    private function concurrentProducts(): void
    {
        $jobs = [];
        foreach (['CONCURRENTE_A', 'CONCURRENTE_B'] as $suffix) {
            $id = $this->createPurchase($suffix);
            $jobs[] = ['purchase' => $id, 'attributes' => $this->receiptFor($id, $suffix), 'policy' => $this->policy];
        }
        $before = $this->db()->table('lote')->where('id_producto', $this->products['a']['id'])->sum('cantidad_disponible');
        $results = $this->context->concurrent('update', $jobs);
        $this->assertConcurrent($results, false);
        $after = $this->db()->table('lote')->where('id_producto', $this->products['a']['id'])->sum('cantidad_disponible');
        $this->assertSame(app(ConversionPresentacionService::class)->sumar((string) $before, '200'), (string) $after);
        $this->context->report['concurrency_shared_product'] = $results;
    }

    private function screens(): void
    {
        foreach (['/compras', '/compras/nueva', '/compras/proveedores', '/compras/proveedores/nuevo',
            '/compras/proveedores/'.$this->supplier, '/compras/proveedores/'.$this->supplier.'/editar', '/compras/'.$this->purchase] as $path) {
            $this->assertSame(200, $this->http('GET', $path)->getStatusCode(), $path);
        }
        $draft = Compra::where('estado', 'BORRADOR')->orderBy('id_compra')->firstOrFail();
        $this->assertSame(200, $this->http('GET', $this->receiptPath((int) $draft->getKey()))->getStatusCode());
        $search = $this->http('GET', '/compras/presentaciones?buscar='.urlencode($this->fixtureName('PRODUCTO-a')));
        $this->assertSame(200, $search->getStatusCode());
        $data = json_decode($search->getContent(), true, 16, JSON_THROW_ON_ERROR)['data'];
        $this->assertCount(1, $data);
        $this->assertSame((string) $this->units['a'], $data[0]['id']);
        $this->assertSame(401, $this->http('GET', '/compras', [], null)->getStatusCode());
        $other = $this->db()->table('usuario')->where('id_usuario', '<>', 1)->orderBy('id_usuario')->value('id_usuario');
        $this->assertNotNull($other);
        $this->assertSame(403, $this->http('GET', '/compras', [], (int) $other)->getStatusCode());
        $this->assertSame(419, $this->http('POST', '/compras', [], 1, false)->getStatusCode());
        $provider = Proveedor::with('compras.detalles.unidadComercial')->findOrFail($this->supplier);
        $this->assertGreaterThan(0, $provider->compras->count());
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
        foreach ($this->products as $fixture) {
            $product = Producto::findOrFail($fixture['id']);
            $units = $product->unidadesComerciales()->get();
            foreach ($product->lotes()->get() as $lot) {
                $rows = $lot->existenciasPresentacion()->get();
                $this->assertSame($units->count(), $rows->count());
                $this->assertSame((string) $lot->cantidad_disponible, app(InventarioMatrizService::class)->saldoFisico($rows, $units));
            }
        }
        foreach (Compra::where('id_proveedor', $this->supplier)->with('detalles')->get() as $c) {
            app(CompraRecepcionService::class)->cuadrar($c, $c->detalles);
            $this->assertSame($c->estado === 'CONFIRMADA' ? 1 : 0, $this->db()->table('movimiento_presentacion')->where('id_compra', $c->getKey())->count());
        }
        $checks = $this->db()->selectOne('SELECT @@check_constraint_checks AS checks_active,@@foreign_key_checks AS fk_active');
        $this->assertContains($checks->checks_active, ['1', 1, 'ON']);
        $this->assertContains($checks->fk_active, ['1', 1, 'ON']);
        $this->assertFalse($this->db()->getPdo()->inTransaction());
        $this->context->report['integrity'] = ['tables' => 37, 'pk' => $pk, 'fk' => $fk, 'unique' => $uq, 'check' => $ck, 'migrations' => 41,
            'records_before' => 198, 'records_after' => $after['records'], 'matrix_complete' => true, 'balances_reconciled' => true,
            'financial_totals_exact' => true, 'single_movement_per_confirmed_purchase' => true, 'check_table' => $this->context->checkTargetTables()];
    }

    private function assertConcurrent(array $results, bool $mustWait): void
    {
        $this->assertSame([302, 302], array_column($results, 'http_status'));
        $this->assertNotSame($results[0]['connection_id'], $results[1]['connection_id']);
        $waits = [];
        foreach ($results as $result) {
            $this->assertSame(1, $result['read_only']);
            $this->assertSame($this->context->database(), $result['database']);
            $this->assertCount(1, $result['lock_trace']);
            $this->assertSame(1, $result['lock_trace'][0]['transaction_level']);
            $waits[] = $result['lock_trace'][0]['wait_ms'];
        }
        if ($mustWait) {
            $this->assertGreaterThanOrEqual(50, max($waits));
        }
    }

    private function createPurchase(string $suffix, ?array $lines = null): int
    {
        $data = ['fecha' => '2026-11-28', 'nro_documento' => $this->fixtureName($suffix), 'id_proveedor' => (string) $this->supplier,
            'detalles' => $lines ?? [['id_unidad_comercial' => (string) $this->units['a'], 'cantidad' => '1', 'costo_unitario' => '1.0000']]];
        $this->assertSame(302, $this->http('POST', '/compras', $data)->getStatusCode());

        return (int) $this->db()->table('compra')->where('id_proveedor', $this->supplier)->where('nro_documento', $data['nro_documento'])->value('id_compra');
    }

    private function receiptFor(int $id, string $suffix, bool $split = false): array
    {
        $rows = [];
        foreach (Compra::with(['detalles' => static fn (HasMany $q): HasMany => $q->orderBy('id_detalle_compra')])->findOrFail($id)->detalles as $index => $detail) {
            $quantities = $split && $index === 0 ? ['2', '1'] : [(string) $detail->cantidad];
            $lots = [];
            foreach ($quantities as $lotIndex => $quantity) {
                $lots[] = ['codigo_lote' => $this->fixtureName($suffix.'-'.$index.'-'.$lotIndex), 'cantidad' => $quantity, 'fecha_fabricacion' => '2026-01-01',
                    'fecha_vencimiento' => '2030-12-31', 'id_posicion' => (string) $this->position()];
            }
            $rows[] = ['id_detalle_compra' => (string) $detail->getKey(), 'lotes' => $lots];
        }

        return ['detalles' => $rows];
    }

    private function assertRowsAndStructure(array $before, array $after): void
    {
        foreach ($before['tables'] as $table => $meta) {
            $this->assertSame($meta['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
            $this->assertSame($meta['structure_sha256'], $after['tables'][$table]['structure_sha256'], $table);
        }
    }

    private function assertInventoryUnchanged(array $before, array $after): void
    {
        foreach (['lote', 'existencia_presentacion', 'movimiento_presentacion', 'detalle_movimiento_presentacion', 'nota_ingreso', 'detalle_ingreso'] as $table) {
            $this->assertSame($before['tables'][$table]['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
        }
    }

    private function db(): MySqlConnection
    {
        return $this->context->connection();
    }

    private function position(): int
    {
        return (int) $this->db()->table('posicion')->orderBy('id_posicion')->value('id_posicion');
    }

    private function receiptPath(int $id): string
    {
        return '/compras/'.$id.'/recepcion';
    }

    private function fixtureName(string $suffix): string
    {
        return 'F7-'.$this->context->nonce().'-'.$suffix;
    }

    private function http(string $method, string $path, array $data = [], ?int $actor = 1, bool $csrf = true): Response
    {
        $response = $this->context->request($method, $path, $data, $actor, $csrf);
        $this->context->report['http'][] = ['case' => $this->context->report['active_case'], 'method' => $method, 'path' => $path, 'status' => $response->getStatusCode()];

        return $response;
    }
}
