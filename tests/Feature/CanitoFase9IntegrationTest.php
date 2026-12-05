<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Models\User;
use App\Models\Venta;
use App\Services\ImporteCompraService;
use App\Services\InventarioMatrizService;
use App\Services\VentaConfirmacionService;
use App\Support\CanitoFase9Database;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\JoinClause;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CanitoFase9IntegrationTest extends TestCase
{
    private static ?CanitoFase9Database $authorized = null;

    private static bool $closureOnly = false;

    private CanitoFase9Database $context;

    private array $initial = [];

    private int $product;

    private int $supplier;

    private int $purchase;

    private array $units = [];

    private array $policy = [];

    private array $receipt = [];

    private array $mixed = [];

    private array $lots = [];

    private int $sale;

    public static function authorize(CanitoFase9Database $context, bool $closureOnly = false): void
    {
        self::$authorized = $context;
        self::$closureOnly = $closureOnly;
    }

    public function test_complete_cycle_requires_the_private_authorized_runner(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('Solo el ejecutor privado autoriza una base nueva de integración en 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        if (self::$closureOnly) {
            $this->completeReadOnlyClosure();

            return;
        }
        $this->assertFalse(app()->runningUnitTests());
        $this->initial = $this->context->targetSnapshot();
        $this->assertSame(411, $this->initial['records']);
        foreach ([
            'administrador_con_clave_actual_y_login_normalizado' => 'login', 'registro_producto_presentaciones_proveedor' => 'catalog',
            'habilitacion_explicita_politica_y_matriz' => 'activation', 'compra_y_recepcion_completa_multilote' => 'receive',
            'matriz_sin_duplicados_y_presentacion_posterior' => 'matrix', 'venta_mixta_fefo_y_aperturas' => 'sell',
            'reintentos_sin_duplicar_compra_recepcion_venta' => 'retries', 'fefo_multiples_lotes_cajas_completas' => 'multipleLots',
            'atomicidad_registro_compra' => 'atomicPurchase', 'atomicidad_recepcion' => 'atomicReceipt', 'atomicidad_venta' => 'atomicSale',
            'concurrencia_recepcion_y_venta' => 'crossConcurrency', 'concurrencia_mismo_comprobante' => 'duplicateConcurrency',
            'concurrencia_sin_stock_negativo' => 'stockConcurrency', 'proteccion_conversion_y_existencias_historicas' => 'history',
            'navegacion_seguridad_y_capturas_html_reales' => 'screens', 'integridad_37_tablas_y_todas_las_restricciones' => 'integrity',
        ] as $name => $method) {
            $this->context->report['active_case'] = $name;
            try {
                $this->{$method}();
                $this->context->report['cases'][] = ['case' => $name, 'status' => 'PASSED'];
            } catch (Throwable $error) {
                $this->context->report['cases'][] = ['case' => $name, 'status' => 'FAILED'];
                $this->context->report['failure'] = ['class' => $error::class, 'code' => (string) $error->getCode(),
                    'assertion' => $error instanceof AssertionFailedError ? substr($error->getMessage(), 0, 1500) : null];
                throw $error;
            }
        }
        $this->context->report['status'] = 'PASSED';
    }

    private function login(): void
    {
        $this->context->savePage('login', '/login', null);
        $result = $this->context->verifyAdministratorLogin();
        $this->assertSame(302, $result['http_status']);
        $this->assertSame('1', $result['id_usuario']);
        $this->assertTrue($result['hash_unchanged']);
        $this->assertTrue($result['active']);
        $this->assertTrue($result['administrator']);
        $this->context->report['administrator_login'] = $result;
        $this->context->savePage('dashboard', '/dashboard');
        $this->context->savePage('producto_nuevo', '/catalogo/productos/nuevo');
        $this->context->savePage('proveedor_nuevo', '/compras/proveedores/nuevo');
    }

    private function catalog(): void
    {
        $template = $this->db()->table('producto')->first();
        $form = $this->db()->table('forma_farmaceutica')->insertGetId(['nombre' => $this->fixtureName('Tableta'), 'descripcion' => 'Forma explícita del escenario integral'], 'id_forma_farmaceutica');
        $data = ['nombre' => $this->fixtureName('Paracetamol demostración'), 'concentracion' => '500 mg', 'contenido' => 'Tableta',
            'descripcion' => 'Prueba integral desechable; sin uso en producción.', 'estado' => 'ACTIVO', 'stock_minimo' => '10', 'requiere_vencimiento' => '1',
            'id_categoria' => (string) $this->db()->table('categoria')->where('estado', 'ACTIVO')->value('id_categoria'),
            'id_forma_farmaceutica' => (string) $form, 'id_medida' => (string) $template->id_medida,
            'base' => ['nombre' => 'Tableta', 'sigla' => 'TAB', 'descripcion' => null, 'cod_barra' => null]];
        $this->assertSame(302, $this->http('POST', '/catalogo/productos', $data)->getStatusCode());
        $this->product = (int) $this->db()->table('producto')->where('nombre', $data['nombre'])->value('id_producto');
        $this->units['base'] = (int) $this->db()->table('unidad_comercial')->where('id_producto', $this->product)->sole()->id_unidad_comercial;
        $this->addUnit('blister', 'Blíster de 10', '10', $this->units['base'], '5.5');
        $this->addUnit('box', 'Caja de 100', '100', $this->units['blister'], '50');
        $this->assertSame(1, $this->db()->table('unidad_comercial')->where('id_producto', $this->product)->where('es_unidad_base', 1)->count());
        $this->assertSame('INACTIVO', UnidadComercial::findOrFail($this->units['box'])->estado);
        $supplier = ['nombre' => $this->fixtureName('Proveedor demostración'), 'razon_social' => 'Distribuidora sintética', 'nit' => $this->fixtureName('NIT'), 'telefono' => '70000000', 'correo' => 'demo@example.test', 'direccion' => 'Ubicación sintética'];
        $this->assertSame(302, $this->http('POST', '/compras/proveedores', $supplier)->getStatusCode());
        $this->supplier = (int) $this->db()->table('proveedor')->where('nit', $supplier['nit'])->value('id_proveedor');
        $this->context->report['cycle'] = ['id_producto' => $this->product, 'units' => $this->units, 'id_proveedor' => $this->supplier];
    }

    private function activation(): void
    {
        $this->assertSame(422, $this->http('PATCH', $this->unitPath('base'), $this->unitPayload('base', true))->getStatusCode());
        $rules = [];
        foreach ($this->units as $key => $id) {
            $u = UnidadComercial::findOrFail($id);
            $rules[$id] = ['operaciones' => $key === 'box' ? ['compra', 'venta'] : ['venta'], 'permite_fraccionamiento' => $key !== 'base',
                'factor_conversion_base' => (string) $u->factor_conversion_base, 'id_unidad_fraccionamiento' => $u->id_unidad_fraccionamiento === null ? null : (int) $u->id_unidad_fraccionamiento];
        }
        $this->policy = ['version' => '0.0.1', 'entornos' => [['host' => '127.0.0.1', 'port' => 3317, 'server_id' => 3317, 'database' => $this->context->database(),
            'productos' => [$this->product => ['id_forma_farmaceutica' => (int) Producto::findOrFail($this->product)->id_forma_farmaceutica,
                'id_unidad_base' => $this->units['base'], 'tipo_envase_primario' => 'tableta', 'presentaciones' => $rules]]]]];
        config(['presentaciones' => $this->policy]);
        foreach (['base', 'blister', 'box'] as $key) {
            $this->assertSame(302, $this->http('PATCH', $this->unitPath($key), $this->unitPayload($key, true))->getStatusCode());
        }
        $this->context->report['synthetic_policy_scope'] = 'Solo producto y presentaciones nuevos de esta base; habilitación manual por PATCH, nunca automática.';
    }

    private function receive(): void
    {
        $this->context->savePage('compra_nueva', '/compras/nueva');
        $this->purchase = $this->createPurchase('COMPRA_PRINCIPAL', '3');
        $this->receipt = $this->receiptData($this->purchase, [['ANTIGUO', '1', '2032-12-31'], ['PROXIMO', '2', '2031-12-31']]);
        $this->context->savePage('recepcion', '/compras/'.$this->purchase.'/recepcion');
        $this->assertSame(302, $this->http('POST', '/compras/'.$this->purchase.'/recepcion', $this->receipt)->getStatusCode());
        $this->assertSame('CONFIRMADA', Compra::findOrFail($this->purchase)->estado);
        foreach (['ANTIGUO' => '100', 'PROXIMO' => '200'] as $label => $quantity) {
            $l = $this->db()->table('lote')->where('codigo_lote', $this->fixtureName($label))->sole();
            $this->lots[$label] = (int) $l->id_lote;
            $this->assertSame($quantity, $l->cantidad_inicial);
            $this->assertSame($quantity, $l->cantidad_disponible);
            $this->assertSame((string) $this->product, $l->id_producto);
            $this->assertSame(3, $this->db()->table('existencia_presentacion')->where('id_lote', $l->id_lote)->count());
        }
        $this->assertSame(1, $this->db()->table('movimiento_presentacion')->where('id_compra', $this->purchase)->count());
        $this->context->report['cycle']['id_compra'] = $this->purchase;
        $this->context->report['cycle']['lots'] = $this->lots;
    }

    private function matrix(): void
    {
        $before = $this->balance();
        $moves = $this->db()->table('movimiento_presentacion')->count();
        $this->addUnit('extra', 'Envase demostrativo de 10', '10', $this->units['base'], '5.5');
        $this->assertSame('INACTIVO', UnidadComercial::findOrFail($this->units['extra'])->estado);
        $this->assertSame(2, $this->db()->table('existencia_presentacion')->where('id_unidad_comercial', $this->units['extra'])->count());
        $this->assertSame('0', (string) $this->db()->table('existencia_presentacion')->where('id_unidad_comercial', $this->units['extra'])->sum('cantidad'));
        $this->assertSame($before, $this->balance());
        $this->assertSame($moves, $this->db()->table('movimiento_presentacion')->count());
        app(InventarioMatrizService::class)->inicializar($this->product, User::findOrFail(1));
        $this->assertSame(8, $this->db()->table('existencia_presentacion')->where('id_producto', $this->product)->count());
        $this->context->savePage('unidad_edicion', '/catalogo/productos/'.$this->product.'/presentaciones/'.$this->units['box'].'/editar');
    }

    private function sell(): void
    {
        $this->mixed = $this->saleData('VENTA_MIXTA', [['blister', '1'], ['base', '3']], [['medio' => 'EFECTIVO', 'monto' => '2.5'], ['medio' => 'QR', 'monto' => '5.25', 'referencia_pago' => 'DEMO-INTEGRAL']]);
        $this->sale = $this->confirmSale($this->mixed);
        $v = Venta::findOrFail($this->sale);
        $this->assertSame('7.7500', $v->monto_total);
        $this->assertCount(2, $v->pagos);
        foreach ($v->detalles as $d) {
            $this->assertSame((string) $this->lots['PROXIMO'], $d->asignacionesLote->sole()->id_lote);
        }
        $this->assertSame('287', $this->balance());
        foreach (['box' => '1', 'blister' => '8', 'base' => '7', 'extra' => '0'] as $key => $quantity) {
            $this->assertSame($quantity, $this->db()->table('existencia_presentacion')->where('id_lote', $this->lots['PROXIMO'])->where('id_unidad_comercial', $this->units[$key])->value('cantidad'));
        }
        $moves = $this->db()->table('movimiento_presentacion')->where('id_venta', $this->sale)->get();
        $this->assertCount(2, $moves->where('tipo', 'APERTURA'));
        $this->assertCount(1, $moves->where('tipo', 'VENTA'));
        $this->context->report['cycle']['id_venta_mixta'] = $this->sale;
        $this->context->report['cycle']['remaining_after_mixed'] = '287';
        $this->context->savePage('venta_detalle', '/ventas/'.$this->sale);
        $this->context->savePage('lote', '/inventario/productos/'.$this->product.'/lotes/'.$this->lots['PROXIMO']);
    }

    private function retries(): void
    {
        $before = $this->context->targetSnapshot();
        $this->assertSame(422, $this->http('POST', '/compras', $this->purchaseData('COMPRA_PRINCIPAL', '3'))->getStatusCode());
        $this->assertSame(302, $this->http('POST', '/compras/'.$this->purchase.'/recepcion', $this->receipt)->getStatusCode());
        $this->assertSame(302, $this->http('POST', '/ventas', $this->mixed)->getStatusCode());
        $this->unchanged($before);
    }

    private function multipleLots(): void
    {
        $id = $this->confirmSale($this->saleData('DOS_CAJAS', [['box', '2']]));
        $assignments = Venta::findOrFail($id)->detalles->sole()->asignacionesLote;
        $this->assertCount(2, $assignments);
        $this->assertSame('100', $assignments->firstWhere('id_lote', $this->lots['PROXIMO'])->cantidad);
        $this->assertSame('100', $assignments->firstWhere('id_lote', $this->lots['ANTIGUO'])->cantidad);
        $this->assertSame('87', $this->balance());
    }

    private function atomicPurchase(): void
    {
        $before = $this->context->targetSnapshot();
        $armed = true;
        $this->db()->listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into `detalle_compra`')) {
                $armed = false;
                throw new RuntimeException('FALLO_SINTETICO_COMPRA_F9');
            }
        });
        $this->assertSame(500, $this->http('POST', '/compras', $this->purchaseData('FALLO_REGISTRO', '1'))->getStatusCode());
        $this->assertFalse($armed);
        $this->unchanged($before);
    }

    private function atomicReceipt(): void
    {
        $id = $this->createPurchase('FALLO_RECEPCION', '1');
        $data = $this->receiptData($id, [['FALLO_RECEPCION', '1', '2033-12-31']]);
        $before = $this->context->targetSnapshot();
        $armed = true;
        $this->db()->listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into `detalle_movimiento_presentacion`')) {
                $armed = false;
                throw new RuntimeException('FALLO_SINTETICO_RECEPCION_F9');
            }
        });
        $this->assertSame(500, $this->http('POST', '/compras/'.$id.'/recepcion', $data)->getStatusCode());
        $this->assertFalse($armed);
        $this->unchanged($before);
        $this->assertSame('BORRADOR', Compra::findOrFail($id)->estado);
    }

    private function atomicSale(): void
    {
        $before = $this->context->targetSnapshot();
        $armed = true;
        $this->db()->listen(static function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with($event->sql, 'insert into `detalle_pago`')) {
                $armed = false;
                throw new RuntimeException('FALLO_SINTETICO_VENTA_F9');
            }
        });
        $this->assertSame(500, $this->http('POST', '/ventas', $this->saleData('FALLO_VENTA', [['base', '10']]))->getStatusCode());
        $this->assertFalse($armed);
        $this->unchanged($before);
    }

    private function crossConcurrency(): void
    {
        $id = $this->createPurchase('COMPRA_CONCURRENTE', '1');
        $data = $this->receiptData($id, [['CONCURRENTE', '1', '2033-12-31']]);
        $results = $this->concurrent([
            ['kind' => 'receipt', 'purchase' => $id, 'attributes' => $data, 'policy' => $this->policy],
            ['kind' => 'sale', 'attributes' => $this->saleData('VENTA_CON_RECEPCION', [['base', '5']]), 'policy' => $this->policy],
        ]);
        $this->assertSame([302, 302], array_column($results, 'http_status'));
        $this->assertSame('182', $this->balance());
        $lot = $this->db()->table('lote')->where('codigo_lote', $this->fixtureName('CONCURRENTE'))->sole();
        $this->assertSame(4, $this->db()->table('existencia_presentacion')->where('id_lote', $lot->id_lote)->count());
        $this->assertSame('0', $this->db()->table('existencia_presentacion')->where('id_lote', $lot->id_lote)->where('id_unidad_comercial', $this->units['extra'])->value('cantidad'));
        $this->context->report['concurrency_purchase_sale'] = $results;
    }

    private function duplicateConcurrency(): void
    {
        $job = ['kind' => 'sale', 'attributes' => $this->saleData('COMPROBANTE_CONCURRENTE', [['base', '1']]), 'policy' => $this->policy];
        $results = $this->concurrent([$job, $job]);
        $this->assertSame([302, 302], array_column($results, 'http_status'));
        $this->assertSame($results[0]['location'], $results[1]['location']);
        $this->assertSame('181', $this->balance());
        $this->context->report['concurrency_duplicate_sale'] = $results;
    }

    private function stockConcurrency(): void
    {
        $jobs = [];
        foreach (['A', 'B'] as $label) {
            $jobs[] = ['kind' => 'sale', 'attributes' => $this->saleData('STOCK_'.$label, [['base', '150']]), 'policy' => $this->policy];
        }
        $results = $this->concurrent($jobs);
        $statuses = array_column($results, 'http_status');
        sort($statuses);
        $this->assertSame([302, 422], $statuses);
        $this->assertSame('31', $this->balance());
        $this->context->report['concurrency_stock'] = $results;
    }

    private function history(): void
    {
        $before = $this->context->targetSnapshot();
        $data = $this->unitPayload('box', true);
        $data['factor_conversion_base'] = '200';
        $this->assertSame(422, $this->http('PATCH', $this->unitPath('box'), $data)->getStatusCode());
        $data = $this->unitPayload('base', true);
        $data['estado'] = 'INACTIVO';
        $this->assertSame(422, $this->http('PATCH', $this->unitPath('base'), $data)->getStatusCode());
        $this->unchanged($before);
    }

    private function screens(): void
    {
        $pages = ['catalogo' => '/catalogo/productos?buscar='.urlencode($this->fixtureName('Paracetamol demostración')), 'producto' => '/catalogo/productos/'.$this->product,
            'producto_edicion' => '/catalogo/productos/'.$this->product.'/editar', 'unidad_nueva' => '/catalogo/productos/'.$this->product.'/presentaciones/nueva',
            'proveedores' => '/compras/proveedores?buscar='.urlencode($this->fixtureName('Proveedor demostración')), 'proveedor' => '/compras/proveedores/'.$this->supplier,
            'proveedor_edicion' => '/compras/proveedores/'.$this->supplier.'/editar', 'compras' => '/compras?id_proveedor='.$this->supplier, 'compra' => '/compras/'.$this->purchase,
            'inventario' => '/inventario?buscar='.urlencode($this->fixtureName('Paracetamol demostración')), 'inventario_producto' => '/inventario/productos/'.$this->product,
            'movimientos' => '/inventario/movimientos?id_producto='.$this->product, 'ventas' => '/ventas?buscar='.urlencode($this->fixtureName('VENTA_MIXTA')), 'venta_nueva' => '/ventas/nueva'];
        foreach ($pages as $name => $path) {
            $this->context->savePage($name, $path);
        }
        $this->context->savePage('movimiento', '/inventario/movimientos/'.$this->db()->table('movimiento_presentacion')->where('id_venta', $this->sale)->where('tipo', 'VENTA')->value('id_movimiento_presentacion'));
        app('session')->flashInput($this->saleData('VISTA_CARRITO', [['blister', '1'], ['base', '3']], [['medio' => 'EFECTIVO', 'monto' => '2.5'], ['medio' => 'QR', 'monto' => '5.25']]));
        $this->context->savePage('venta_carrito', '/ventas/nueva');
        app('session')->forget('_old_input');
        $this->accessAndSearch();
    }

    private function accessAndSearch(): void
    {
        $this->assertSame(302, $this->http('POST', '/logout')->getStatusCode());
        $this->assertSame(401, $this->http('GET', '/ventas', [], null)->getStatusCode());
        $this->assertSame(403, $this->http('GET', '/compras', [], 2)->getStatusCode());
        $this->assertSame(419, $this->context->request('POST', '/ventas', $this->mixed, 1, false)->getStatusCode());
        foreach (['/ventas/presentaciones?buscar='.urlencode($this->fixtureName('Paracetamol demostración')), '/compras/presentaciones?buscar='.urlencode($this->fixtureName('Paracetamol demostración')),
            '/catalogo/categorias', '/catalogo/formas-farmaceuticas', '/catalogo/unidades-medida'] as $path) {
            $this->assertSame(200, $this->http('GET', $path)->getStatusCode());
        }
    }

    private function completeReadOnlyClosure(): void
    {
        $r = $this->context->report;
        $this->initial = $r['source_before'];
        $this->product = $r['cycle']['id_producto'];
        $this->supplier = $r['cycle']['id_proveedor'];
        $this->purchase = $r['cycle']['id_compra'];
        $this->sale = $r['cycle']['id_venta_mixta'];
        $this->units = $r['cycle']['units'];
        $this->lots = $r['cycle']['lots'];
        $this->units['extra'] = (int) $this->db()->table('unidad_comercial')->where('id_producto', $this->product)->where('nombre', 'Envase demostrativo de 10')->value('id_unidad_comercial');
        $rules = [];
        foreach (['base', 'blister', 'box'] as $key) {
            $u = UnidadComercial::findOrFail($this->units[$key]);
            $rules[$u->getKey()] = ['operaciones' => $key === 'box' ? ['compra', 'venta'] : ['venta'], 'permite_fraccionamiento' => $key !== 'base',
                'factor_conversion_base' => (string) $u->factor_conversion_base, 'id_unidad_fraccionamiento' => $u->id_unidad_fraccionamiento === null ? null : (int) $u->id_unidad_fraccionamiento];
        }
        config(['presentaciones' => ['version' => '0.0.1', 'entornos' => [['host' => '127.0.0.1', 'port' => 3317, 'server_id' => 3317, 'database' => $this->context->database(),
            'productos' => [$this->product => ['id_forma_farmaceutica' => (int) Producto::findOrFail($this->product)->id_forma_farmaceutica,
                'id_unidad_base' => $this->units['base'], 'tipo_envase_primario' => 'tableta', 'presentaciones' => $rules]]]]]]);
        foreach ($r['pages'] as $page) {
            $this->assertSame($page['sha256'], hash_file('sha256', $page['file']));
        }
        app('auth')->login(User::findOrFail(1), false);
        $this->assertSame(200, $this->http('GET', '/ventas', [], null)->getStatusCode());
        $this->context->report['active_case'] = 'navegacion_seguridad_y_capturas_html_reales';
        $this->accessAndSearch();
        $this->context->report['cases'][] = ['case' => 'navegacion_seguridad_y_capturas_html_reales', 'status' => 'PASSED'];
        $this->context->report['active_case'] = 'integridad_37_tablas_y_todas_las_restricciones';
        $this->integrity();
        $this->context->report['cases'][] = ['case' => 'integridad_37_tablas_y_todas_las_restricciones', 'status' => 'PASSED'];
        $this->context->report['status'] = 'PASSED';
    }

    private function integrity(): void
    {
        $after = $this->context->targetSnapshot();
        $this->assertCount(37, $after['tables']);
        $this->assertSame(41, $after['migrations']);
        $pk = 0;
        $fk = 0;
        $unique = 0;
        $checks = 0;
        foreach ($after['tables'] as $table => $meta) {
            $this->assertSame($this->initial['tables'][$table]['structure_sha256'], $meta['structure_sha256'], $table);
            $fk += count($meta['structure']['references']);
            $checks += count($meta['structure']['checks']);
            $names = array_unique(array_column(array_filter($meta['structure']['indexes'], static fn (array $r): bool => (string) $r['NON_UNIQUE'] === '0'), 'INDEX_NAME'));
            $pk += in_array('PRIMARY', $names, true) ? 1 : 0;
            $unique += count(array_diff($names, ['PRIMARY']));
        }
        $this->assertSame([37, 42, 27, 118], [$pk, $fk, $unique, $checks]);
        $schema = require dirname(__DIR__, 2).'/database/canito_schema.php';
        $switches = $this->db()->selectOne('SELECT @@foreign_key_checks AS fk_active, @@check_constraint_checks AS ck_active');
        $this->assertSame('1', (string) $switches->fk_active);
        $this->assertSame('1', (string) $switches->ck_active);
        foreach ($schema['tables'] as $table => $definition) {
            foreach ($definition['checks'] as $name => $clause) {
                $this->assertSame(0, $this->db()->table($table)->whereRaw('NOT ('.$clause.')')->count(), $name);
            }
            foreach ($definition['foreign_keys'] as $name => $key) {
                $query = $this->db()->table($table.' as c')->leftJoin($key['table'].' as p', static function (JoinClause $join) use ($key): void {
                    foreach ($key['columns'] as $i => $column) {
                        $join->on('c.'.$column, '=', 'p.'.$key['references'][$i]);
                    }
                });
                foreach ($key['columns'] as $column) {
                    $query->whereNotNull('c.'.$column);
                }
                $this->assertSame(0, $query->whereNull('p.'.$key['references'][0])->count(), $name);
            }
        }
        foreach (Venta::where('nro_comprobante', 'like', $this->fixtureName('').'%')->get() as $v) {
            app(VentaConfirmacionService::class)->cuadrar($v);
        }
        app(InventarioMatrizService::class)->verificarCompleta(Producto::findOrFail($this->product));
        $this->assertSame('31', $this->balance());
        $this->assertSame(12, $this->db()->table('existencia_presentacion')->where('id_producto', $this->product)->count());
        $this->assertSame(1, $this->db()->table('unidad_comercial')->where('id_producto', $this->product)->where('es_unidad_base', 1)->count());
        $this->context->report['check_table'] = $this->context->checkTargetTables();
        $this->context->report['final_counts'] = ['tables' => 37, 'migrations' => 41, 'records' => $after['records'], 'pk' => $pk, 'fk' => $fk, 'unique' => $unique, 'check' => $checks];
        $this->context->report['cycle']['remaining_final_base'] = $this->balance();
    }

    private function addUnit(string $key, string $label, string $factor, int $destination, string $price): void
    {
        $this->assertSame(302, $this->http('POST', '/catalogo/productos/'.$this->product.'/presentaciones', ['nombre' => $label,
            'sigla' => strtoupper($key), 'descripcion' => null, 'cod_barra' => null, 'factor_conversion_base' => $factor,
            'id_unidad_fraccionamiento' => (string) $destination, 'precio_venta' => $price])->getStatusCode());
        $this->units[$key] = (int) $this->db()->table('unidad_comercial')->where('id_producto', $this->product)->where('nombre', $label)->value('id_unidad_comercial');
    }

    private function unitPayload(string $key, bool $enable): array
    {
        $u = UnidadComercial::findOrFail($this->units[$key]);

        return ['nombre' => $u->nombre, 'sigla' => $u->sigla, 'descripcion' => $u->descripcion, 'cod_barra' => $u->cod_barra, 'factor_conversion_base' => (string) $u->factor_conversion_base,
            'id_unidad_fraccionamiento' => $u->id_unidad_fraccionamiento, 'precio_venta' => $key === 'base' ? '0.75' : $u->precio_venta,
            'estado' => $enable ? 'ACTIVO' : 'INACTIVO', 'habilitada_compra' => $enable && $key === 'box' ? '1' : '0', 'habilitada_venta' => $enable ? '1' : '0'];
    }

    private function purchaseData(string $label, string $quantity): array
    {
        return ['fecha' => '2026-12-03', 'nro_documento' => $this->fixtureName($label), 'id_proveedor' => (string) $this->supplier,
            'detalles' => [['id_unidad_comercial' => (string) $this->units['box'], 'cantidad' => $quantity, 'costo_unitario' => '30']]];
    }

    private function createPurchase(string $label, string $quantity): int
    {
        $data = $this->purchaseData($label, $quantity);
        $this->assertSame(302, $this->http('POST', '/compras', $data)->getStatusCode());

        return (int) $this->db()->table('compra')->where('nro_documento', $data['nro_documento'])->value('id_compra');
    }

    private function receiptData(int $id, array $lots): array
    {
        return ['detalles' => [['id_detalle_compra' => (string) Compra::findOrFail($id)->detalles->sole()->getKey(), 'lotes' => array_map(fn (array $l): array => ['codigo_lote' => $this->fixtureName($l[0]), 'cantidad' => $l[1], 'fecha_fabricacion' => '2026-01-01', 'fecha_vencimiento' => $l[2],
            'id_posicion' => (string) $this->db()->table('posicion')->value('id_posicion')], $lots)]]];
    }

    private function saleData(string $label, array $lines, ?array $payments = null): array
    {
        $details = [];
        $subtotals = [];
        foreach ($lines as [$key, $quantity]) {
            $u = UnidadComercial::findOrFail($this->units[$key]);
            $details[] = ['id_unidad_comercial' => (string) $u->getKey(), 'cantidad' => $quantity, 'precio_esperado' => $u->precio_venta];
            $subtotals[] = app(ImporteCompraService::class)->subtotal($quantity, $u->precio_venta);
        }

        return ['nro_comprobante' => $this->fixtureName($label), 'id_cliente' => null, 'detalles' => $details, 'pagos' => $payments ?? [['medio' => 'EFECTIVO', 'monto' => app(ImporteCompraService::class)->total($subtotals)]]];
    }

    private function confirmSale(array $data): int
    {
        $this->assertSame(302, $this->http('POST', '/ventas', $data)->getStatusCode());

        return (int) $this->db()->table('venta')->where('nro_comprobante', $data['nro_comprobante'])->value('id_venta');
    }

    private function unchanged(array $before): void
    {
        $after = $this->context->targetSnapshot();
        foreach ($before['tables'] as $table => $meta) {
            $this->assertSame($meta['rows_sha256'], $after['tables'][$table]['rows_sha256'], $table);
            $this->assertSame($meta['structure_sha256'], $after['tables'][$table]['structure_sha256'], $table);
        }
    }

    private function concurrent(array $jobs): array
    {
        $results = $this->context->concurrent('update', $jobs);
        $this->assertCount(2, array_unique(array_column($results, 'connection_id')));
        foreach ($results as $r) {
            $this->assertSame(1, $r['read_only']);
            $this->assertSame($this->context->database(), $r['database']);
            $this->assertSame(1, $r['lock_trace'][0]['transaction_level']);
        }

        return $results;
    }

    private function unitPath(string $key): string
    {
        return '/catalogo/productos/'.$this->product.'/presentaciones/'.$this->units[$key];
    }

    private function balance(): string
    {
        return (string) $this->db()->table('lote')->where('id_producto', $this->product)->sum('cantidad_disponible');
    }

    private function fixtureName(string $label): string
    {
        return 'F9-'.$this->context->nonce().'-'.$label;
    }

    private function db(): MySqlConnection
    {
        return $this->context->connection();
    }

    private function http(string $method, string $path, array $data = [], ?int $actor = 1): Response
    {
        $response = $this->context->request($method, $path, $data, $actor);
        $this->context->report['http'][] = ['method' => $method, 'path' => $path, 'status' => $response->getStatusCode()];

        return $response;
    }
}
