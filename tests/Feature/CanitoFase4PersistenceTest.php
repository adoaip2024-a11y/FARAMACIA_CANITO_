<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ProductoAdministracionService;
use App\Support\CanitoFase4Database;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoFase4PersistenceTest extends TestCase
{
    private static ?CanitoFase4Database $authorized = null;

    private CanitoFase4Database $context;

    private array $payload;

    private int $productId;

    private int $baseId;

    private int $nonAdministrator;

    private int $categoryA;

    private int $categoryB;

    private int $inactiveCategory;

    public static function authorize(CanitoFase4Database $context): void
    {
        self::$authorized = $context;
    }

    public function test_real_persistence_only_in_explicitly_authorized_disposable_database(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('Requiere el ejecutor privado de fase 4 y una base nueva expresamente autorizada en 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        $this->assertFalse(app()->runningUnitTests(), 'CSRF debe estar activo sin la excepción de PHPUnit.');
        foreach ([
            'registro_y_base_unica' => 'registration',
            'atomicidad_fallo_entre_producto_y_base' => 'atomicity',
            'validacion_servidor' => 'validation',
            'edicion_sin_historial' => 'editBeforeHistory',
            'edicion_con_historial_e_inventario' => 'editWithHistory',
            'autorizacion_y_csrf' => 'security',
            'concurrencia_codigo_de_barras' => 'concurrentBarcode',
            'concurrencia_edicion_base_unica' => 'concurrentEdit',
            'concurrencia_rechazo_segunda_base' => 'concurrentBase',
            'integridad_estructura_y_tablas' => 'integrity',
        ] as $name => $method) {
            $this->context->report['active_case'] = $name;
            $this->{$method}();
            $this->context->report['cases'][] = ['case' => $name, 'status' => 'PASSED'];
        }
        $this->context->report['status'] = 'PASSED';
    }

    private function registration(): void
    {
        $db = $this->context->connection();
        $this->payload = [
            'nombre' => 'FASE4-'.$this->context->nonce().'-ALTA',
            'concentracion' => '500 mg', 'contenido' => 'Tableta individual', 'descripcion' => 'Validación ñ y 🧪',
            'estado' => 'ACTIVO', 'stock_minimo' => '18446744073709551615', 'requiere_vencimiento' => '1',
            'id_categoria' => (string) $db->table('categoria')->where('estado', 'ACTIVO')->orderBy('id_categoria')->value('id_categoria'),
            'id_forma_farmaceutica' => (string) $db->table('forma_farmaceutica')->orderBy('id_forma_farmaceutica')->value('id_forma_farmaceutica'),
            'id_medida' => (string) $db->table('umedida')->orderBy('id_medida')->value('id_medida'),
            'base' => ['nombre' => 'Base F4 '.$this->context->nonce(), 'sigla' => 'F4', 'cod_barra' => '000-F4-'.$this->context->nonce().'-AbC', 'descripcion' => null],
        ];
        $trace = [];
        $capture = static function (Model $model) use (&$trace): void {
            $trace[] = ['table' => $model->getTable(), 'level' => $model->getConnection()->transactionLevel(), 'pdo' => spl_object_id($model->getConnection()->getPdo()), 'in_transaction' => $model->getConnection()->getPdo()->inTransaction()];
        };
        $name = $this->payload['nombre'];
        $baseName = $this->payload['base']['nombre'];
        Producto::created(static function (Producto $p) use ($name, $capture): void {
            if ($p->nombre === $name) {
                $capture($p);
            }
        });
        UnidadComercial::created(static function (UnidadComercial $u) use ($baseName, $capture): void {
            if ($u->nombre === $baseName) {
                $capture($u);
            }
        });
        $beforeP = $db->table('producto')->count();
        $beforeU = $db->table('unidad_comercial')->count();
        $this->assertSame(200, $this->context->request('GET', '/catalogo/productos/nuevo')->getStatusCode());
        $response = $this->context->request('POST', '/catalogo/productos', $this->payload);
        $this->assertSame(302, $response->getStatusCode(), 'El alta real debe redirigir a la ficha.');
        $p = $db->table('producto')->where('nombre', $name)->first();
        $this->assertNotNull($p);
        $this->productId = (int) $p->id_producto;
        $units = $db->table('unidad_comercial')->where('id_producto', $this->productId)->get();
        $this->assertCount(1, $units);
        $u = $units->first();
        $this->baseId = (int) $u->id_unidad_comercial;
        $this->assertSame('18446744073709551615', $p->stock_minimo);
        $this->assertSame('Validación ñ y 🧪', $p->descripcion);
        $this->assertSame('1', $u->es_unidad_base);
        $this->assertSame('1', $u->factor_conversion_base);
        $this->assertNull($u->id_unidad_fraccionamiento);
        $this->assertSame((string) $this->productId, $u->producto_base_unico);
        $this->assertSame('0', $u->habilitada_compra);
        $this->assertSame('0', $u->habilitada_venta);
        $this->assertNull($u->precio_venta);
        $this->assertSame($beforeP + 1, $db->table('producto')->count());
        $this->assertSame($beforeU + 1, $db->table('unidad_comercial')->count());
        $this->assertCount(2, $trace);
        $this->assertSame([1, 1], array_column($trace, 'level'));
        $this->assertSame([true, true], array_column($trace, 'in_transaction'));
        $this->assertSame($trace[0]['pdo'], $trace[1]['pdo']);
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->context->report['creation_transaction'] = $trace;
        $this->context->report['records_created'][] = ['table' => 'producto', 'id' => $this->productId, 'name' => $name];
        $this->context->report['records_created'][] = ['table' => 'unidad_comercial', 'id' => $this->baseId, 'id_producto' => $this->productId, 'factor' => '1', 'base' => true];
    }

    private function atomicity(): void
    {
        $db = $this->context->connection();
        $name = 'FASE4-'.$this->context->nonce().'-FALLO';
        $base = 'BASE_FALLO_'.$this->context->nonce();
        $failedId = null;
        $level = null;
        Producto::created(static function (Producto $p) use ($name, &$failedId): void {
            if ($p->nombre === $name) {
                $failedId = (int) $p->getKey();
            }
        });
        UnidadComercial::creating(static function (UnidadComercial $u) use ($base, &$level): void {
            if ($u->nombre === $base) {
                $level = $u->getConnection()->transactionLevel();
                throw new RuntimeException('FASE4_FALLO_INYECTADO');
            }
        });
        $data = $this->payload;
        $data['nombre'] = $name;
        $data['base']['nombre'] = $base;
        $data['base']['cod_barra'] = 'FALLO-'.$this->context->nonce();
        $beforeP = $db->table('producto')->count();
        $beforeU = $db->table('unidad_comercial')->count();
        try {
            app(ProductoAdministracionService::class)->registrar($data);
            $this->fail('La inyección de fallo no interrumpió el alta.');
        } catch (RuntimeException $e) {
            $this->assertSame('FASE4_FALLO_INYECTADO', $e->getMessage());
        }
        $this->assertNotNull($failedId);
        $this->assertSame(1, $level);
        $this->assertSame(0, $db->table('producto')->where('id_producto', $failedId)->count());
        $this->assertSame(0, $db->table('unidad_comercial')->where('id_producto', $failedId)->count());
        $this->assertSame($beforeP, $db->table('producto')->count());
        $this->assertSame($beforeU, $db->table('unidad_comercial')->count());
        $this->assertFalse($db->getPdo()->inTransaction());
        $this->context->report['atomicity'] = ['failed_product_id' => $failedId, 'remaining_product_rows' => 0, 'remaining_base_rows' => 0, 'transaction_level_at_failure' => $level, 'rolled_back' => true];
    }

    private function validation(): void
    {
        $db = $this->context->connection();
        $count = $db->table('producto')->count();
        $data = $this->payload;
        $data['base']['cod_barra'] = 'VALIDACION-'.$this->context->nonce();
        $data['id_categoria'] = '1844674407370955161';
        $r = $this->context->request('POST', '/catalogo/productos', $data);
        $this->assertSame(422, $r->getStatusCode());
        $this->assertArrayHasKey('id_categoria', json_decode($r->getContent(), true)['errors']);
        $data = $this->payload;
        $data['base']['factor_conversion_base'] = 2;
        $r = $this->context->request('POST', '/catalogo/productos', $data);
        $this->assertSame(422, $r->getStatusCode());
        $this->assertArrayHasKey('base', json_decode($r->getContent(), true)['errors']);
        $r = $this->context->request('POST', '/catalogo/productos', []);
        $this->assertSame(422, $r->getStatusCode());
        $this->assertArrayHasKey('nombre', json_decode($r->getContent(), true)['errors']);
        $this->assertSame($count, $db->table('producto')->count());
    }

    private function editBeforeHistory(): void
    {
        $db = $this->context->connection();
        foreach (['ACTIVO', 'ACTIVO', 'INACTIVO'] as $i => $state) {
            $id = (int) $db->table('categoria')->insertGetId(['nombre' => 'FASE4-'.$this->context->nonce().'-CAT'.$i, 'descripcion' => null, 'estado' => $state]);
            match ($i) {
                0 => $this->categoryA = $id,1 => $this->categoryB = $id,2 => $this->inactiveCategory = $id
            };
            $this->context->report['records_created'][] = ['table' => 'categoria', 'id' => $id, 'state' => $state];
        }
        $before = $this->context->targetSnapshot();
        $data = $this->payload;
        unset($data['base']);
        $data['nombre'] = 'FASE4-'.$this->context->nonce().'-EDITADO';
        $data['concentracion'] = '250 mg';
        $data['descripcion'] = 'Edición permitida sin historial';
        $data['stock_minimo'] = '35';
        $data['id_categoria'] = (string) $this->categoryA;
        $r = $this->context->request('PATCH', '/catalogo/productos/'.$this->productId, $data);
        $this->assertSame(302, $r->getStatusCode());
        $p = $db->table('producto')->where('id_producto', $this->productId)->first();
        $this->assertSame('250 mg', $p->concentracion);
        $this->assertSame('35', $p->stock_minimo);
        $this->assertSame((string) $this->categoryA, $p->id_categoria);
        $this->assertOtherTablesUnchanged($before, $this->context->targetSnapshot(), ['producto']);
        $this->payload = array_merge($data, ['base' => $this->payload['base']]);
    }

    private function editWithHistory(): void
    {
        $db = $this->context->connection();
        $location = $db->table('posicion')->orderBy('id_posicion')->value('id_posicion');
        $this->assertNotNull($location);
        $fixture = $db->transaction(function () use ($db, $location): array {
            $lot = (int) $db->table('lote')->insertGetId(['codigo_lote' => 'F4-'.$this->context->nonce(), 'fecha_fabricacion' => '2026-11-01', 'fecha_vencimiento' => '2027-11-01', 'cantidad_disponible' => '10', 'cantidad_inicial' => '10', 'estado' => 'ACTIVO', 'id_detalle_compra' => null, 'id_posicion' => $location, 'id_producto' => $this->productId]);
            $ep = (int) $db->table('existencia_presentacion')->insertGetId(['cantidad' => '10', 'id_lote' => $lot, 'id_producto' => $this->productId, 'id_unidad_comercial' => $this->baseId]);
            $note = (int) $db->table('nota_ingreso')->insertGetId(['fecha' => '2026-11-27', 'hora' => '12:00:00', 'estado' => 'CONFIRMADA', 'motivo' => 'INVENTARIO_INICIAL', 'nro_doc' => 'F4-NI-'.$this->context->nonce(), 'observacion' => 'Fixture de validación de Catálogo', 'id_usuario' => 1]);
            $di = (int) $db->table('detalle_ingreso')->insertGetId(['cantidad' => '10', 'id_ingreso' => $note, 'id_lote' => $lot, 'id_unidad_comercial' => $this->baseId]);
            $move = (int) $db->table('movimiento_presentacion')->insertGetId(['tipo' => 'INGRESO', 'fecha' => '2026-11-27 12:00:00', 'clave_operacion' => 'F4-INGRESO-'.$this->context->nonce(), 'observacion' => 'Fixture de inventario inicial', 'id_usuario' => 1, 'id_compra' => null, 'id_venta' => null, 'id_ingreso' => $note, 'id_egreso' => null]);
            $detail = (int) $db->table('detalle_movimiento_presentacion')->insertGetId(['cantidad' => '10', 'id_movimiento_presentacion' => $move, 'id_existencia_presentacion' => $ep, 'id_detalle_venta_lote' => null]);

            return ['lote' => $lot, 'existencia_presentacion' => $ep, 'nota_ingreso' => $note, 'detalle_ingreso' => $di, 'movimiento_presentacion' => $move, 'detalle_movimiento_presentacion' => $detail];
        });
        foreach ($fixture as $table => $id) {
            $this->context->report['records_created'][] = ['table' => $table, 'id' => $id];
        }
        $before = $this->context->targetSnapshot();
        $data = $this->payload;
        unset($data['base']);
        $data['nombre'] = 'FASE4-'.$this->context->nonce().'-HISTORICO';
        $data['stock_minimo'] = '45';
        $data['descripcion'] = 'Corrección descriptiva con historial';
        $data['id_categoria'] = (string) $this->categoryB;
        $data['estado'] = 'INACTIVO';
        $this->assertSame(302, $this->context->request('PATCH', '/catalogo/productos/'.$this->productId, $data)->getStatusCode());
        $after = $this->context->targetSnapshot();
        $this->assertOtherTablesUnchanged($before, $after, ['producto']);
        $this->payload = array_merge($data, ['base' => $this->payload['base']]);
        foreach (['concentracion' => '1000 mg', 'contenido' => 'Contenido diferente', 'id_forma_farmaceutica' => '2', 'requiere_vencimiento' => '0'] as $field => $value) {
            $invalid = $data;
            $invalid[$field] = $value;
            $r = $this->context->request('PATCH', '/catalogo/productos/'.$this->productId, $invalid);
            $this->assertSame(422, $r->getStatusCode(), 'La identidad histórica debe conservarse.');
        }
        $this->assertOtherTablesUnchanged($after, $this->context->targetSnapshot(), []);
        $units = $db->table('unidad_comercial')->where('id_producto', $this->productId)->get();
        $this->assertCount(1, $units);
        $this->assertSame((string) $this->baseId, $units[0]->id_unidad_comercial);
        $this->assertSame('1', $units[0]->factor_conversion_base);
        $this->assertSame('10', $db->table('existencia_presentacion')->where('id_existencia_presentacion', $fixture['existencia_presentacion'])->value('cantidad'));
        $this->context->report['editing'] = ['product_id' => $this->productId, 'base_id' => $this->baseId, 'historical_identity_protected' => true, 'inventory_fixture' => $fixture, 'inventory_unchanged' => true];
    }

    private function security(): void
    {
        $db = $this->context->connection();
        $role = (int) $db->table('rol')->insertGetId(['nombre' => 'Vendedor F4 '.$this->context->nonce(), 'descripcion' => null, 'estado' => 'ACTIVO']);
        $employee = (int) $db->table('empleado')->insertGetId(['nombre' => 'Operador de prueba', 'paterno' => 'Fase4', 'materno' => null, 'sueldo' => '0.0000', 'telefono' => null, 'fecha_contratacion' => '2026-11-27', 'ci' => 'F4-'.$this->context->nonce(), 'direccion' => null, 'estado' => 'ACTIVO']);
        $this->nonAdministrator = (int) $db->table('usuario')->insertGetId(['login' => 'f4_'.$this->context->nonce(), 'password' => Hash::make(bin2hex(random_bytes(24))), 'estado' => 'ACTIVO', 'fecha_creacion' => '2026-11-27 12:00:00', 'id_empleado' => $employee, 'id_rol' => $role, 'remember_token' => null]);
        foreach (['rol' => $role, 'empleado' => $employee, 'usuario' => $this->nonAdministrator] as $table => $id) {
            $this->context->report['records_created'][] = ['table' => $table, 'id' => $id, 'fixture' => 'non_administrator'];
        }
        $data = $this->payload;
        $data['base']['cod_barra'] = 'SEGURIDAD-'.$this->context->nonce();
        $count = $db->table('producto')->count();
        $this->assertSame(401, $this->context->request('POST', '/catalogo/productos', $data, null)->getStatusCode());
        $this->assertSame(403, $this->context->request('POST', '/catalogo/productos', $data, $this->nonAdministrator)->getStatusCode());
        $this->assertSame(419, $this->context->request('POST', '/catalogo/productos', $data, 1, false)->getStatusCode());
        $this->assertSame($count, $db->table('producto')->count());
        $this->context->report['security'] = ['unauthenticated' => 401, 'non_administrator' => 403, 'missing_csrf' => 419, 'invalid_fields' => 422, 'application_user_fixture' => $this->nonAdministrator];
    }

    private function concurrentBarcode(): void
    {
        $db = $this->context->connection();
        $p = $db->table('producto')->count();
        $u = $db->table('unidad_comercial')->count();
        $a = $this->payload;
        $b = $this->payload;
        $a['nombre'] = 'FASE4-'.$this->context->nonce().'-RACE-A';
        $b['nombre'] = 'FASE4-'.$this->context->nonce().'-RACE-B';
        $a['base']['cod_barra'] = $b['base']['cod_barra'] = 'RACE-'.$this->context->nonce();
        $results = $this->context->concurrent('create', [$a, $b]);
        $statuses = array_column($results, 'http_status');
        sort($statuses);
        $this->assertSame([302, 422], $statuses);
        $this->assertNotSame($results[0]['connection_id'], $results[1]['connection_id']);
        $this->assertSame($p + 1, $db->table('producto')->count());
        $this->assertSame($u + 1, $db->table('unidad_comercial')->count());
        $unit = $db->table('unidad_comercial')->where('cod_barra', $a['base']['cod_barra'])->first();
        $this->assertNotNull($unit);
        $this->assertSame(1, $db->table('unidad_comercial')->where('id_producto', $unit->id_producto)->count());
        $this->context->report['concurrent_barcode'] = $results;
        $this->context->report['records_created'][] = ['table' => 'producto', 'id' => (int) $unit->id_producto, 'fixture' => 'concurrent_winner'];
        $this->context->report['records_created'][] = ['table' => 'unidad_comercial', 'id' => (int) $unit->id_unidad_comercial, 'id_producto' => (int) $unit->id_producto, 'fixture' => 'concurrent_winner'];
    }

    private function concurrentEdit(): void
    {
        $before = $this->context->targetSnapshot();
        $a = $this->payload;
        $b = $this->payload;
        unset($a['base'],$b['base']);
        $a['nombre'] = 'FASE4-'.$this->context->nonce().'-CAMBIO-A';
        $b['nombre'] = 'FASE4-'.$this->context->nonce().'-CAMBIO-B';
        $results = $this->context->concurrent('update', [['id' => $this->productId, 'attributes' => $a], ['id' => $this->productId, 'attributes' => $b]]);
        $this->assertSame([302, 302], array_column($results, 'http_status'));
        $this->assertNotSame($results[0]['connection_id'], $results[1]['connection_id']);
        $this->assertOtherTablesUnchanged($before, $this->context->targetSnapshot(), ['producto']);
        $this->assertSame(1, $this->context->connection()->table('unidad_comercial')->where('id_producto', $this->productId)->where('es_unidad_base', 1)->count());
        $this->context->report['concurrent_edits'] = $results;
    }

    private function concurrentBase(): void
    {
        $before = $this->context->targetSnapshot();
        $results = $this->context->concurrent('duplicate_base', [['id' => $this->productId], ['id' => $this->productId]]);
        $this->assertSame(['uq_uc_base', 'uq_uc_base'], array_column($results, 'constraint'));
        $this->assertNotSame($results[0]['connection_id'], $results[1]['connection_id']);
        $this->assertOtherTablesUnchanged($before, $this->context->targetSnapshot(), []);
        $this->context->report['concurrent_duplicate_base'] = $results;
    }

    private function integrity(): void
    {
        $db = $this->context->connection();
        $this->assertSame(0, $db->table('producto')->whereNotExists(static function (Builder $q): void {
            $q->selectRaw('1')->from('unidad_comercial')->whereColumn('unidad_comercial.id_producto', 'producto.id_producto')->where('es_unidad_base', 1);
        })->count());
        $this->assertSame(0, $db->table('unidad_comercial')->whereNotExists(static function (Builder $q): void {
            $q->selectRaw('1')->from('producto')->whereColumn('producto.id_producto', 'unidad_comercial.id_producto');
        })->count());
        $snapshot = $this->context->targetSnapshot();
        $this->assertCount(37, $snapshot['tables']);
        $this->assertSame(41, $snapshot['migrations']);
        $pk = 0;
        $fk = 0;
        $uq = 0;
        $ck = 0;
        foreach ($snapshot['tables'] as $table) {
            $indexes = $table['structure']['indexes'];
            $pk += count(array_unique(array_column(array_filter($indexes, static fn (array $i): bool => $i['INDEX_NAME'] === 'PRIMARY'), 'INDEX_NAME')));
            $uq += count(array_unique(array_column(array_filter($indexes, static fn (array $i): bool => $i['INDEX_NAME'] !== 'PRIMARY' && $i['NON_UNIQUE'] === '0'), 'INDEX_NAME')));
            $fk += count($table['structure']['references']);
            $ck += count($table['structure']['checks']);
        }
        $this->assertSame([37, 42, 27, 118], [$pk, $fk, $uq, $ck]);
        $check = $this->context->checkTargetTables();
        $this->assertCount(37, $check);
        $this->context->report['integrity'] = ['tables' => 37, 'pk' => $pk, 'fk' => $fk, 'unique' => $uq, 'check' => $ck, 'migrations' => 41, 'check_table' => $check, 'orphan_products' => 0, 'orphan_units' => 0];
    }

    private function assertOtherTablesUnchanged(array $before, array $after, array $allowed): void
    {
        $this->assertSame(array_keys($before['tables']), array_keys($after['tables']));
        foreach ($before['tables'] as $name => $table) {
            $this->assertSame($table['structure_sha256'],$after['tables'][$name]['structure_sha256'],'Definición alterada: '.$name);
            if (! in_array($name,$allowed,true)) {
                $this->assertSame($table['rows_sha256'],$after['tables'][$name]['rows_sha256'],'Contenido alterado: '.$name);
                $this->assertSame($table['row_count'],$after['tables'][$name]['row_count'],'Recuento alterado: '.$name);
            }
        }
    }
}
