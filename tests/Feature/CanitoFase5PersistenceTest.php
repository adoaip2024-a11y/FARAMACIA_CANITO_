<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use App\Services\PoliticaPresentacionService;
use App\Services\UnidadComercialAdministracionService;
use App\Services\UnidadComercialHistorialService;
use App\Support\CanitoFase5Database;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CanitoFase5PersistenceTest extends TestCase
{
    private static ?CanitoFase5Database $authorized = null;

    private CanitoFase5Database $context;

    private array $fixtures = [];

    private array $units = [];

    private array $initial = [];

    public static function authorize(CanitoFase5Database $context): void
    {
        self::$authorized = $context;
    }

    public function test_real_phase5_requires_an_explicit_new_disposable_database(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('Solo el ejecutor privado autorizado puede crear y utilizar la nueva base de fase 5 en 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        $this->assertFalse(app()->runningUnitTests(), 'CSRF debe permanecer activo.');
        $this->initial = $this->context->targetSnapshot();
        $this->assertSame(99, $this->initial['records']);
        foreach ([
            'registro_y_estado_inicial' => 'registration',
            'conversiones_enteras_y_limites' => 'conversions',
            'rechazo_divisibilidad_ciclos_y_producto_ajeno' => 'invalidRelations',
            'proteccion_unidad_base' => 'baseProtection',
            'proteccion_factores_y_destinos_historicos' => 'historyProtection',
            'proteccion_movimientos_y_existencias' => 'inventoryProtection',
            'edicion_permitida_sin_historial' => 'editing',
            'atomicidad_alta_y_edicion' => 'atomicity',
            'concurrencia_codigos_de_barras' => 'concurrentBarcode',
            'concurrencia_ciclos' => 'concurrentCycles',
            'concurrencia_edicion' => 'concurrentEdit',
            'politica_y_bloqueo_de_habilitaciones' => 'policy',
            'seguridad_autorizacion_y_csrf' => 'security',
            'integridad_final_y_ausencia_de_movimientos_nuevos' => 'integrity',
        ] as $name => $method) {
            $this->context->report['active_case'] = $name;
            try {
                $this->{$method}();
                $this->context->report['cases'][] = ['case' => $name, 'status' => 'PASSED'];
            } catch (Throwable $error) {
                $this->context->report['cases'][] = ['case' => $name, 'status' => 'FAILED'];
                $this->context->report['failure'] = ['class' => $error::class, 'code' => (string) $error->getCode(),
                    'assertion' => $error instanceof AssertionFailedError ? substr($error->getMessage(), 0, 2000) : null];
                throw $error;
            }
        }
        $this->context->report['status'] = 'PASSED';
    }

    private function registration(): void
    {
        $db = $this->context->connection();
        $this->assertSame(200, $this->http('GET', '/login', [], null)->getStatusCode());
        $templates = $db->table('producto')->orderBy('id_producto')->limit(2)->get();
        $this->assertCount(2, $templates);
        $category = $db->table('categoria')->where('estado', 'ACTIVO')->orderBy('id_categoria')->value('id_categoria');
        foreach (['a', 'b'] as $index => $key) {
            $template = $templates[$index];
            $name = $this->fixtureName('PRODUCTO-'.$key);
            $payload = ['nombre' => $name, 'concentracion' => '500 mg', 'contenido' => 'Pieza o envase completo de prueba',
                'descripcion' => 'Fixture desechable F5', 'estado' => 'ACTIVO', 'stock_minimo' => '0', 'requiere_vencimiento' => '1',
                'id_categoria' => (string) $category, 'id_forma_farmaceutica' => (string) $template->id_forma_farmaceutica,
                'id_medida' => (string) $template->id_medida,
                'base' => ['nombre' => $this->fixtureName('BASE-'.$key), 'sigla' => 'F5', 'descripcion' => null, 'cod_barra' => null]];
            $this->assertSame(302, $this->http('POST', '/catalogo/productos', $payload)->getStatusCode());
            $product = $db->table('producto')->where('nombre', $name)->first();
            $this->assertNotNull($product);
            $base = $db->table('unidad_comercial')->where('id_producto', $product->id_producto)->sole();
            $this->assertSame('1', $base->es_unidad_base);
            $this->assertSame('1', $base->factor_conversion_base);
            $this->assertNull($base->id_unidad_fraccionamiento);
            $this->assertSame('0', $base->habilitada_compra);
            $this->assertSame('0', $base->habilitada_venta);
            $this->fixtures[$key] = ['product' => (int) $product->id_producto, 'base' => (int) $base->id_unidad_comercial];
            $this->context->report['records_created'][] = ['table' => 'producto', 'id' => (int) $product->id_producto, 'fixture' => $key];
            $this->context->report['records_created'][] = ['table' => 'unidad_comercial', 'id' => (int) $base->id_unidad_comercial, 'base' => true, 'product' => (int) $product->id_producto];
        }
        $trace = [];
        $expected = $this->fixtureName('BLISTER');
        UnidadComercial::created(static function (UnidadComercial $unit) use ($expected, &$trace): void {
            if ($unit->nombre === $expected) {
                $trace[] = ['level' => $unit->getConnection()->transactionLevel(), 'in_transaction' => $unit->getConnection()->getPdo()->inTransaction()];
            }
        });
        $this->units['blister'] = $this->create('a', 'BLISTER', '10', $this->fixtures['a']['base']);
        $this->units['box'] = $this->create('a', 'CAJA', '100', $this->units['blister']);
        $this->units['one_box'] = $this->create('b', 'CAJA_UNA_AMPOLLA', '1', $this->fixtures['b']['base']);
        $this->units['ampoule_box'] = $this->create('b', 'CAJA_DIEZ_AMPOLLAS', '10', $this->fixtures['b']['base']);
        $this->assertSame([['level' => 1, 'in_transaction' => true]], $trace);
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->context->report['creation_transaction'] = $trace;
    }

    private function conversions(): void
    {
        $conversion = app(ConversionPresentacionService::class);
        $db = $this->context->connection();
        $box = $db->table('unidad_comercial')->where('id_unidad_comercial', $this->units['box'])->first();
        $blister = $db->table('unidad_comercial')->where('id_unidad_comercial', $this->units['blister'])->first();
        $this->assertSame('300', $conversion->cantidadBase('3', $box->factor_conversion_base));
        $this->assertSame('10', $conversion->unidadesDestino($box->factor_conversion_base, $blister->factor_conversion_base));
        $this->assertSame('10', $conversion->unidadesDestino($blister->factor_conversion_base, '1'));
        $this->assertSame('1', $conversion->unidadesDestino('1', '1'));
        $this->units['max'] = $this->create('b', 'LIMITE_UNSIGNED', '18446744073709551615', $this->fixtures['b']['base']);
        $this->assertSame('18446744073709551615', $db->table('unidad_comercial')->where('id_unidad_comercial', $this->units['max'])->value('factor_conversion_base'));
        foreach (['0', '-1', '1.5', '1e3', '01', '18446744073709551616'] as $value) {
            $payload = $this->payload('INVALIDO', $value, $this->fixtures['a']['base']);
            $this->rejected($this->http('POST', $this->route('a'), $payload), 'factor_conversion_base');
        }
        $this->context->report['conversions'] = ['boxes' => '3', 'factor_box' => '100', 'base_units' => '300', 'blisters_per_box' => '10',
            'units_per_blister' => '10', 'factor_one_non_base' => $this->units['one_box'], 'maximum_factor' => '18446744073709551615'];
    }

    private function invalidRelations(): void
    {
        $before = $this->context->connection()->table('unidad_comercial')->count();
        $payload = $this->payload('NO_DIVISIBLE', '25', $this->units['blister']);
        $this->rejected($this->http('POST', $this->route('a'), $payload), 'factor_conversion_base');
        $payload = $this->payload('AJENO', '10', $this->fixtures['b']['base']);
        $this->rejected($this->http('POST', $this->route('a'), $payload), 'id_unidad_fraccionamiento');
        $data = $this->editData($this->units['box']);
        $data['id_unidad_fraccionamiento'] = (string) $this->units['box'];
        $this->rejected($this->http('PATCH', $this->route('a').'/'.$this->units['box'], $data), 'id_unidad_fraccionamiento');
        $this->assertSame($before, $this->context->connection()->table('unidad_comercial')->count());
    }

    private function baseProtection(): void
    {
        $base = $this->fixtures['a']['base'];
        $before = $this->unitRow($base);
        $data = $this->editData($base);
        $data['factor_conversion_base'] = '2';
        $this->rejected($this->http('PATCH', $this->route('a').'/'.$base, $data), 'factor_conversion_base');
        $data = $this->editData($base);
        $data['estado'] = 'INACTIVO';
        $this->rejected($this->http('PATCH', $this->route('a').'/'.$base, $data), 'estado');
        $data = $this->payload('BASE_DUPLICADA', '1', $base) + ['es_unidad_base' => 1];
        $this->rejected($this->http('POST', $this->route('a'), $data), 'es_unidad_base');
        $this->assertSame($before, $this->unitRow($base));
    }

    private function historyProtection(): void
    {
        $db = $this->context->connection();
        $historical = null;
        foreach (UnidadComercial::on($db->getName())->where('es_unidad_base', false)->orderBy('id_unidad_comercial')->get() as $unit) {
            $baseId = $db->table('unidad_comercial')->where('id_producto', $unit->id_producto)->where('es_unidad_base', 1)->value('id_unidad_comercial');
            if ((string) $unit->id_unidad_fraccionamiento !== (string) $baseId
                && app(UnidadComercialHistorialService::class)->resumen($unit)['utilizada']) {
                $historical = $unit;
                break;
            }
        }
        $this->assertNotNull($historical, 'Se requiere una presentación histórica ya restaurada; no se fabrican compras.');
        $id = (int) $historical->getKey();
        $before = $this->unitRow($id);
        $route = '/catalogo/productos/'.$historical->id_producto.'/presentaciones/'.$id;
        $data = $this->editData($id);
        $data['factor_conversion_base'] = app(ConversionPresentacionService::class)->cantidadBase('2', $data['factor_conversion_base']);
        $this->rejected($this->http('PATCH', $route, $data), 'factor_conversion_base');
        $base = $db->table('unidad_comercial')->where('id_producto', $historical->id_producto)->where('es_unidad_base', 1)->value('id_unidad_comercial');
        $this->assertNotSame((string) $base, (string) $historical->id_unidad_fraccionamiento, 'El fixture debe permitir un destino alternativo válido.');
        $data = $this->editData($id);
        $data['id_unidad_fraccionamiento'] = (string) $base;
        $this->rejected($this->http('PATCH', $route, $data), 'factor_conversion_base');
        $this->assertSame($before, $this->unitRow($id));
        $this->context->report['historical_protection'] = ['unit' => $id, 'factor_and_destination_rejected' => true, 'rows_unchanged' => true];
    }

    private function inventoryProtection(): void
    {
        $db = $this->context->connection();
        $fixture = $db->table('detalle_movimiento_presentacion as d')
            ->join('existencia_presentacion as e', 'e.id_existencia_presentacion', '=', 'd.id_existencia_presentacion')
            ->where('e.cantidad', '>', 0)->select(['e.id_unidad_comercial', 'e.id_producto', 'e.cantidad'])->first();
        $this->assertNotNull($fixture, 'Se requiere inventario histórico restaurado; no se inicializan existencias.');
        $unit = UnidadComercial::on($db->getName())->findOrFail($fixture->id_unidad_comercial);
        $history = app(UnidadComercialHistorialService::class)->resumen($unit);
        $this->assertSame(['utilizada' => true, 'existencias_positivas' => true], $history);
        $this->assertSame('INACTIVO', $db->table('producto')->where('id_producto', $fixture->id_producto)->value('estado'));
        $before = $this->unitRow((int) $unit->getKey());
        $data = $this->editData((int) $unit->getKey());
        $data['estado'] = 'INACTIVO';
        $this->rejected($this->http('PATCH', '/catalogo/productos/'.$fixture->id_producto.'/presentaciones/'.$unit->getKey(), $data), 'estado');
        $this->assertSame($before, $this->unitRow((int) $unit->getKey()));
        $this->context->report['inventory_protection'] = ['unit' => (int) $unit->getKey(), 'existing_quantity' => $fixture->cantidad,
            'existing_movement_detected' => true, 'deactivation_rejected' => true, 'inventory_written' => false];
    }

    private function editing(): void
    {
        $id = $this->units['ampoule_box'];
        $before = $this->unitRow($id);
        $data = $this->editData($id);
        $data['nombre'] = $this->fixtureName('CAJA_CORREGIDA');
        $data['descripcion'] = 'Corrección permitida ñ 🧪';
        $data['factor_conversion_base'] = '20';
        $this->assertSame(302, $this->http('PATCH', $this->route('b').'/'.$id, $data)->getStatusCode());
        $after = $this->unitRow($id);
        $this->assertSame($data['nombre'], $after['nombre']);
        $this->assertSame('20', $after['factor_conversion_base']);
        foreach (array_diff(array_keys($before), ['nombre', 'descripcion', 'factor_conversion_base']) as $field) {
            $this->assertSame($before[$field], $after[$field], 'Cambio no permitido: '.$field);
        }
    }

    private function atomicity(): void
    {
        $db = $this->context->connection();
        $name = $this->fixtureName('FALLO_DESPUES_INSERT');
        $attempted = null;
        $trace = [];
        UnidadComercial::created(static function (UnidadComercial $unit) use ($name, &$attempted, &$trace): void {
            if ($unit->nombre === $name) {
                $attempted = (int) $unit->getKey();
                $trace[] = ['operation' => 'insert', 'level' => $unit->getConnection()->transactionLevel(), 'in_transaction' => $unit->getConnection()->getPdo()->inTransaction()];
                throw new RuntimeException('F5_FALLO_INSERTADO');
            }
        });
        $before = $db->table('unidad_comercial')->count();
        try {
            app(UnidadComercialAdministracionService::class)->registrar($this->fixtures['a']['product'], $this->payload('FALLO_DESPUES_INSERT', '10', $this->fixtures['a']['base']));
            $this->fail('El fallo debía revertir la inserción real.');
        } catch (RuntimeException $error) {
            $this->assertSame('F5_FALLO_INSERTADO', $error->getMessage());
        }
        $this->assertNotNull($attempted);
        $this->assertSame(0, $db->table('unidad_comercial')->where('id_unidad_comercial', $attempted)->count());
        $this->assertSame($before, $db->table('unidad_comercial')->count());
        $id = $this->units['box'];
        $old = $this->unitRow($id);
        $editName = $this->fixtureName('FALLO_DESPUES_UPDATE');
        UnidadComercial::updated(static function (UnidadComercial $unit) use ($editName, &$trace): void {
            if ($unit->nombre === $editName) {
                $trace[] = ['operation' => 'update', 'level' => $unit->getConnection()->transactionLevel(), 'in_transaction' => $unit->getConnection()->getPdo()->inTransaction()];
                throw new RuntimeException('F5_FALLO_ACTUALIZADO');
            }
        });
        $data = $this->editData($id);
        $data['nombre'] = $editName;
        $data['precio_venta'] = '12.3456';
        try {
            app(UnidadComercialAdministracionService::class)->actualizar($this->fixtures['a']['product'], $id, $data);
            $this->fail('El fallo debía revertir la edición real.');
        } catch (RuntimeException $error) {
            $this->assertSame('F5_FALLO_ACTUALIZADO', $error->getMessage());
        }
        $this->assertSame($old, $this->unitRow($id));
        $this->assertSame([1, 1], array_column($trace, 'level'));
        $this->assertSame([true, true], array_column($trace, 'in_transaction'));
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->context->report['atomicity'] = ['attempted_insert_id' => $attempted, 'remaining_rows' => 0, 'update_fully_reverted' => true, 'trace' => $trace];
    }

    private function concurrentBarcode(): void
    {
        $before = $this->context->connection()->table('unidad_comercial')->count();
        $a = $this->payload('BARCODE_A', '10', $this->fixtures['a']['base']);
        $b = $this->payload('BARCODE_B', '10', $this->fixtures['a']['base']);
        $a['cod_barra'] = $b['cod_barra'] = '000-F5-'.$this->context->nonce();
        $results = $this->context->concurrent('create', [
            ['product' => $this->fixtures['a']['product'], 'attributes' => $a],
            ['product' => $this->fixtures['a']['product'], 'attributes' => $b],
        ]);
        $this->assertConcurrent($results, [302, 422]);
        foreach ($results as $result) {
            if ($result['http_status'] === 422) {
                $this->assertArrayHasKey('cod_barra', $result['errors']);
            }
        }
        $row = $this->context->connection()->table('unidad_comercial')->where('cod_barra', $a['cod_barra'])->sole();
        $this->assertSame($before + 1, $this->context->connection()->table('unidad_comercial')->count());
        $this->assertSame('INACTIVO', $row->estado);
        $this->context->report['records_created'][] = ['table' => 'unidad_comercial', 'id' => (int) $row->id_unidad_comercial, 'fixture' => 'barcode_winner'];
        $this->context->report['concurrent_barcode'] = $results;
    }

    private function concurrentCycles(): void
    {
        $x = $this->create('a', 'CICLO_X', '10', $this->fixtures['a']['base']);
        $y = $this->create('a', 'CICLO_Y', '10', $this->fixtures['a']['base']);
        $a = $this->editData($x);
        $b = $this->editData($y);
        $a['id_unidad_fraccionamiento'] = (string) $y;
        $b['id_unidad_fraccionamiento'] = (string) $x;
        $results = $this->context->concurrent('update', [
            ['product' => $this->fixtures['a']['product'], 'unit' => $x, 'attributes' => $a],
            ['product' => $this->fixtures['a']['product'], 'unit' => $y, 'attributes' => $b],
        ]);
        $this->assertConcurrent($results, [302, 422]);
        $this->assertFalse($this->unitRow($x)['id_unidad_fraccionamiento'] === (string) $y && $this->unitRow($y)['id_unidad_fraccionamiento'] === (string) $x);
        $db = $this->context->connection();
        $product = Producto::on($db->getName())->findOrFail($this->fixtures['a']['product']);
        app(ConversionPresentacionService::class)->validarCadena($product, $product->unidadesComerciales()->get());
        $this->context->report['concurrent_cycles'] = $results;
    }

    private function concurrentEdit(): void
    {
        $id = $this->units['box'];
        $before = $this->unitRow($id);
        $a = $this->editData($id);
        $b = $a;
        $a['nombre'] = $this->fixtureName('EDICION_A');
        $b['nombre'] = $this->fixtureName('EDICION_B');
        $results = $this->context->concurrent('update', [
            ['product' => $this->fixtures['a']['product'], 'unit' => $id, 'attributes' => $a],
            ['product' => $this->fixtures['a']['product'], 'unit' => $id, 'attributes' => $b],
        ]);
        $this->assertConcurrent($results, [302, 302]);
        $after = $this->unitRow($id);
        $this->assertContains($after['nombre'], [$a['nombre'], $b['nombre']]);
        unset($before['nombre'], $after['nombre']);
        $this->assertSame($before, $after);
        $this->context->report['concurrent_edits'] = $results;
    }

    private function policy(): void
    {
        $productId = $this->fixtures['a']['product'];
        $db = $this->context->connection();
        $product = Producto::on($db->getName())->findOrFail($productId);
        $unit = UnidadComercial::on($db->getName())->findOrFail($this->units['blister']);
        $base = UnidadComercial::on($db->getName())->findOrFail($this->fixtures['a']['base']);
        $this->assertNull(app(PoliticaPresentacionService::class)->clasificacion($product, $unit, $base));
        $original = config('presentaciones');
        try {
            config(['presentaciones' => ['version' => '0.0.1', 'entornos' => [[
                'host' => '127.0.0.1', 'port' => 3317, 'database' => $this->context->database(), 'server_id' => 3317,
                'productos' => [$productId => ['id_forma_farmaceutica' => (int) $product->id_forma_farmaceutica,
                    'id_unidad_base' => (int) $base->getKey(), 'tipo_envase_primario' => 'tableta',
                    'presentaciones' => [$unit->getKey() => ['operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true,
                        'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => (int) $base->getKey()]]]],
            ]]]]);
            $this->assertSame('tableta', app(PoliticaPresentacionService::class)->clasificacion($product, $unit, $base)['tipo_envase_primario']);
            foreach (['estado' => 'ACTIVO', 'habilitada_compra' => '1', 'habilitada_venta' => '1'] as $field => $value) {
                $data = $this->editData((int) $unit->getKey());
                $data[$field] = $value;
                $this->rejected($this->http('PATCH', $this->route('a').'/'.$unit->getKey(), $data), 'estado');
            }
        } finally {
            config(['presentaciones' => $original]);
        }
        $this->assertSame('INACTIVO', $this->unitRow((int) $unit->getKey())['estado']);
        $this->context->report['policy'] = ['temporary_test_only_configuration' => true, 'actual_server_identity_checked' => true,
            'no_production_ids_copied' => true, 'commercial_enablement_rejected' => true, 'persistent_config_changed' => false];
    }

    private function security(): void
    {
        $path = $this->route('a');
        $data = $this->payload('SEGURIDAD', '10', $this->fixtures['a']['base']);
        $this->assertSame(401, $this->http('POST', $path, $data, null)->getStatusCode());
        $nonAdmin = $this->context->connection()->table('usuario')->where('id_usuario', '<>', 1)->orderBy('id_usuario')->value('id_usuario');
        $this->assertNotNull($nonAdmin);
        $this->assertSame(403, $this->http('POST', $path, $data, (int) $nonAdmin)->getStatusCode());
        $this->assertSame(419, $this->http('POST', $path, $data, 1, false)->getStatusCode());
    }

    private function integrity(): void
    {
        $db = $this->context->connection();
        $invalid = $db->select('SELECT p.id_producto, COUNT(u.id_unidad_comercial) AS total FROM producto p LEFT JOIN unidad_comercial u ON u.id_producto=p.id_producto AND u.es_unidad_base=1 GROUP BY p.id_producto HAVING total<>1');
        $this->assertSame([], $invalid);
        $after = $this->context->targetSnapshot();
        $this->assertSame(array_keys($this->initial['tables']), array_keys($after['tables']));
        $pk = $fk = $uq = $ck = 0;
        foreach ($this->initial['tables'] as $table => $before) {
            $actual = $after['tables'][$table];
            $this->assertSame($before['structure_sha256'], $actual['structure_sha256'], 'Cambió la estructura: '.$table);
            if (! in_array($table, ['producto', 'unidad_comercial'], true)) {
                $this->assertSame($before['rows_sha256'], $actual['rows_sha256'], 'Cambió una tabla fuera del catálogo: '.$table);
                $this->assertSame($before['row_count'], $actual['row_count']);
            }
            $indexes = $actual['structure']['indexes'];
            $pk += count(array_unique(array_column(array_filter($indexes, static fn (array $i): bool => $i['INDEX_NAME'] === 'PRIMARY'), 'INDEX_NAME')));
            $uq += count(array_unique(array_column(array_filter($indexes, static fn (array $i): bool => $i['INDEX_NAME'] !== 'PRIMARY' && $i['NON_UNIQUE'] === '0'), 'INDEX_NAME')));
            $fk += count($actual['structure']['references']);
            $ck += count($actual['structure']['checks']);
        }
        $this->assertSame([37, 42, 27, 118], [$pk, $fk, $uq, $ck]);
        $this->assertSame(41, $after['migrations']);
        $checks = $db->selectOne('SELECT @@check_constraint_checks AS checks_active, @@foreign_key_checks AS fk_active');
        $this->assertContains($checks->checks_active, ['1', 1, 'ON']);
        $this->assertContains($checks->fk_active, ['1', 1, 'ON']);
        foreach ($this->context->report['records_created'] as $record) {
            if ($record['table'] === 'unidad_comercial' && ! ($record['base'] ?? false)) {
                $unit = $this->unitRow($record['id']);
                $this->assertSame('INACTIVO', $unit['estado']);
                $this->assertSame('0', $unit['es_unidad_base']);
                $this->assertSame('0', $unit['habilitada_compra']);
                $this->assertSame('0', $unit['habilitada_venta']);
                $this->assertNull($unit['producto_base_unico']);
            }
        }
        $checkTable = $this->context->checkTargetTables();
        $this->assertCount(37, $checkTable);
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->context->report['integrity'] = ['tables' => 37, 'pk' => $pk, 'fk' => $fk, 'unique' => $uq, 'check' => $ck,
            'migrations' => 41, 'records_before' => 99, 'records_after' => $after['records'], 'inventory_and_movements_unchanged' => true,
            'all_additional_units_inactive_and_disabled' => true, 'one_base_per_product' => true, 'check_table' => $checkTable];
    }

    private function assertConcurrent(array $results, array $expected): void
    {
        $this->assertCount(2, $results);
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
        $this->assertGreaterThanOrEqual(50, max($waits), 'La prueba debe observar contención real sobre la fila del producto.');
    }

    private function fixtureName(string $suffix): string
    {
        return 'F5-'.$this->context->nonce().'-'.$suffix;
    }

    private function route(string $fixture): string
    {
        return '/catalogo/productos/'.$this->fixtures[$fixture]['product'].'/presentaciones';
    }

    private function http(string $method, string $path, array $data = [], ?int $actor = 1, bool $csrf = true): Response
    {
        $response = $this->context->request($method, $path, $data, $actor, $csrf);
        $this->context->report['http'][] = ['case' => $this->context->report['active_case'], 'method' => $method, 'path' => $path, 'status' => $response->getStatusCode()];

        return $response;
    }

    private function rejected(Response $response, string $field): void
    {
        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey($field, json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR)['errors']);
    }

    private function payload(string $suffix, string $factor, int $destination): array
    {
        return ['nombre' => $this->fixtureName($suffix), 'sigla' => 'F5', 'descripcion' => null, 'cod_barra' => null,
            'factor_conversion_base' => $factor, 'id_unidad_fraccionamiento' => (string) $destination, 'precio_venta' => null];
    }

    private function create(string $fixture, string $suffix, string $factor, int $destination): int
    {
        $data = $this->payload($suffix, $factor, $destination);
        $this->assertSame(302, $this->http('POST', $this->route($fixture), $data)->getStatusCode());
        $row = $this->context->connection()->table('unidad_comercial')->where('nombre', $data['nombre'])->sole();
        $this->assertSame('INACTIVO', $row->estado);
        $this->assertSame('0', $row->es_unidad_base);
        $this->assertSame('0', $row->habilitada_compra);
        $this->assertSame('0', $row->habilitada_venta);
        $this->assertSame($factor, $row->factor_conversion_base);
        $this->assertSame((string) $this->fixtures[$fixture]['product'], $row->id_producto);
        $this->assertSame((string) $destination, $row->id_unidad_fraccionamiento);
        $this->context->report['records_created'][] = ['table' => 'unidad_comercial', 'id' => (int) $row->id_unidad_comercial,
            'product' => (int) $row->id_producto, 'factor' => $factor, 'destination' => $destination, 'base' => false];

        return (int) $row->id_unidad_comercial;
    }

    private function unitRow(int $id): array
    {
        return (array) $this->context->connection()->table('unidad_comercial')->where('id_unidad_comercial', $id)->sole();
    }

    private function editData(int $id): array
    {
        return array_intersect_key($this->unitRow($id), array_flip([
            'nombre', 'sigla', 'descripcion', 'cod_barra', 'precio_venta', 'factor_conversion_base',
            'id_unidad_fraccionamiento', 'estado', 'habilitada_compra', 'habilitada_venta',
        ]));
    }
}
