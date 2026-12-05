<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empleado;
use App\Models\FormaFarmaceutica;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Umedida;
use App\Models\User;
use App\Services\CatalogoAuxiliarService;
use App\Services\CategoriaAdministracionService;
use App\Services\ProductoAdministracionService;
use App\Support\CanitoCategoriaValidation;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class CategoriaMariaDbTest extends TestCase
{
    private static ?CanitoCategoriaValidation $authorized = null;

    private CanitoCategoriaValidation $context;

    private int $category;

    private int $product;

    private string $name;

    public static function authorize(CanitoCategoriaValidation $context): void
    {
        self::$authorized = $context;
    }

    public function test_real_categories_require_the_private_disposable_executor(): void
    {
        if (self::$authorized === null) {
            self::markTestSkipped('Solo el ejecutor protegido autoriza persistencia en la nueva base de 3317.');
        }
        $this->context = self::$authorized;
        $this->context->bootApplication();
        $this->context->rememberOriginalRows();
        $this->assertFalse(app()->runningUnitTests(), 'CSRF debe permanecer activo.');
        $this->assertSame(59, $this->context->report['restored_before_tests']['records']);
        $this->assertCount(37, $this->context->report['restored_before_tests']['tables']);
        foreach (['identidad_y_administrador' => 'administrator', 'registro_y_normalizacion' => 'registration',
            'duplicados_y_colacion_mariadb' => 'duplicates', 'edicion_y_estados' => 'editing',
            'relacion_producto_y_eliminacion_protegida' => 'productRelation', 'busqueda_paginacion_y_orden' => 'search',
            'permisos_y_csrf' => 'security', 'atomicidad_y_liberacion_del_bloqueo' => 'atomicity',
            'concurrencia_del_nombre_duplicado' => 'concurrency', 'formularios_navegacion_y_mensajes' => 'screens',
            'integridad_y_conservacion' => 'integrity'] as $name => $method) {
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

    private function administrator(): void
    {
        $identity = $this->context->verifyTargetIdentity();
        $this->assertSame(1, $identity['read_only']);
        $this->assertSame(3317, (int) $identity['port']);
        $user = User::with(['empleado', 'rol'])->findOrFail(1);
        $this->assertTrue($user->isActive());
        $this->assertTrue($user->isAdministrator());
        $this->assertSame(200, $this->context->request('GET', '/login', [], null)->getStatusCode());
        $this->assertSame(200, $this->context->request('GET', '/catalogo/categorias/administrar')->getStatusCode());
        $this->context->report['authentication'] = 'Principal de prueba id_usuario=1 mediante el kernel aislado; no se solicitó ni comprobó nuevamente su contraseña.';
    }

    private function registration(): void
    {
        $this->name = 'Analgesicos CAT-'.substr($this->context->nonce(), 0, 8);
        $this->assertSame(302, $this->context->request('POST', '/catalogo/categorias/administrar',
            ['nombre' => ' '.$this->name.' ', 'descripcion' => ' Alivio del dolor ', 'estado' => 'ACTIVO'])->getStatusCode());
        $category = Categoria::where('nombre', $this->name)->sole();
        $this->category = (int) $category->getKey();
        $this->assertSame('Alivio del dolor', $category->descripcion);
        $this->assertSame('ACTIVO', $category->estado);
        $this->context->report['records_created'][] = ['table' => 'categoria', 'id' => $this->category, 'name' => $this->name];
        $this->assertSame(422, $this->context->request('POST', '/catalogo/categorias/administrar',
            ['nombre' => '', 'estado' => 'ACTIVO'])->getStatusCode());
        $this->assertSame(422, $this->context->request('POST', '/catalogo/categorias/administrar',
            ['nombre' => 'Inválida', 'estado' => 'Activo'])->getStatusCode());
    }

    private function duplicates(): void
    {
        foreach ([$this->name, ' '.strtoupper($this->name).' ', str_replace('Analgesicos', 'Ánalgésicos', $this->name)] as $name) {
            $response = $this->context->request('POST', '/catalogo/categorias/administrar', ['nombre' => $name, 'estado' => 'ACTIVO']);
            $this->assertSame(422, $response->getStatusCode());
            $this->assertArrayHasKey('nombre', json_decode($response->getContent(), true)['errors']);
        }
        $this->assertSame(1, Categoria::where('nombre', $this->name)->count());
    }

    private function editing(): void
    {
        foreach (['INACTIVO', 'ACTIVO'] as $state) {
            $this->assertSame(302, $this->context->request('PATCH', '/catalogo/categorias/administrar/'.$this->category,
                ['nombre' => $this->name, 'descripcion' => 'Descripción revisada', 'estado' => $state])->getStatusCode());
            $this->assertSame($state, Categoria::findOrFail($this->category)->estado);
        }
        $this->assertSame('Descripción revisada', Categoria::findOrFail($this->category)->descripcion);
    }

    private function productRelation(): void
    {
        $form = FormaFarmaceutica::factory()->create();
        $measure = Umedida::factory()->create();
        $product = app(ProductoAdministracionService::class)->registrar(['nombre' => 'Medicamento sintético CAT-'.substr($this->context->nonce(), 0, 8),
            'concentracion' => '500 mg', 'contenido' => '1 tableta', 'descripcion' => null, 'estado' => 'ACTIVO', 'stock_minimo' => '0', 'requiere_vencimiento' => true,
            'id_categoria' => $this->category, 'id_forma_farmaceutica' => $form->getKey(), 'id_medida' => $measure->getKey(),
            'base' => ['nombre' => 'Tableta', 'sigla' => 'TAB', 'descripcion' => null, 'cod_barra' => null]]);
        $this->product = (int) $product->getKey();
        $before = $product->fresh()->getRawOriginal();
        $this->assertSame($this->category, (int) $product->categoria->getKey());
        $this->assertSame($this->product, (int) Categoria::findOrFail($this->category)->productos->sole()->getKey());
        $this->assertSame(422, $this->context->request('DELETE', '/catalogo/categorias/administrar/'.$this->category)->getStatusCode());
        $this->assertNotNull(Categoria::find($this->category));
        $this->assertSame(302, $this->context->request('PATCH', '/catalogo/categorias/administrar/'.$this->category,
            ['nombre' => $this->name, 'descripcion' => 'Con producto asociado', 'estado' => 'INACTIVO'])->getStatusCode());
        $this->assertSame($before, $product->fresh()->getRawOriginal());
        $service = app(CatalogoAuxiliarService::class);
        $this->assertFalse($service->formularioProductos()['categorias']->contains('id_categoria', $this->category));
        $this->assertTrue($service->formularioProductos($product->fresh())['categorias']->contains('id_categoria', $this->category));
        $this->assertSame(302, $this->context->request('PATCH', '/catalogo/categorias/administrar/'.$this->category,
            ['nombre' => $this->name, 'descripcion' => 'Con producto asociado', 'estado' => 'ACTIVO'])->getStatusCode());
        $this->assertTrue($service->formularioProductos()['categorias']->contains('id_categoria', $this->category));
        $this->context->report['records_created'][] = ['table' => 'producto', 'id' => $this->product];
    }

    private function search(): void
    {
        foreach (['Cuidado infantil', 'Vitaminas', 'Símbolos %_!'] as $name) {
            $this->assertSame(302, $this->context->request('POST', '/catalogo/categorias/administrar',
                ['nombre' => $name.' CAT-'.substr($this->context->nonce(), 0, 8), 'descripcion' => 'Familia sintética', 'estado' => 'ACTIVO'])->getStatusCode());
        }
        $service = app(CategoriaAdministracionService::class);
        $this->assertSame(1, $service->listar('Analgesicos', 'ACTIVO')->total());
        $this->assertSame(3, $service->listar('Familia sintética', 'ACTIVO')->total());
        $this->assertSame(1, $service->listar('%_!')->total());
        $this->assertSame(0, $service->listar('Sin coincidencia '.$this->context->nonce())->total());
        $first = $service->listar('', null, 2, 1);
        $second = $service->listar('', null, 2, 2);
        $this->assertCount(2, $first);
        $this->assertCount(2, $second);
        $this->assertSame([], array_intersect($first->pluck('id_categoria')->all(), $second->pluck('id_categoria')->all()));
        $this->assertSame($first->pluck('id_categoria')->all(), $service->listar('', null, 2, 1)->pluck('id_categoria')->all());
        $this->assertSame(200, $this->context->request('GET', '/catalogo/categorias/administrar?buscar=Analgesicos&estado=ACTIVO&por_pagina=2')->getStatusCode());
    }

    private function security(): void
    {
        $role = Rol::factory()->create(['nombre' => 'Vendedor CAT-'.substr($this->context->nonce(), 0, 8)]);
        $vendor = User::factory()->create(['id_rol' => $role->getKey()]);
        $inactive = User::factory()->inactive()->create(['id_rol' => 1]);
        $employee = Empleado::factory()->inactive()->create();
        $inactiveEmployee = User::factory()->create(['id_rol' => 1, 'id_empleado' => $employee->getKey()]);
        foreach ([['GET', '/catalogo/categorias/administrar'], ['GET', '/catalogo/categorias/administrar/nueva'],
            ['GET', '/catalogo/categorias/administrar/'.$this->category.'/editar'], ['POST', '/catalogo/categorias/administrar'],
            ['PATCH', '/catalogo/categorias/administrar/'.$this->category], ['DELETE', '/catalogo/categorias/administrar/'.$this->category]] as [$method, $path]) {
            $this->assertSame(401, $this->context->request($method, $path, [], null)->getStatusCode());
            $this->assertSame(403, $this->context->request($method, $path, [], (int) $vendor->getKey())->getStatusCode());
        }
        foreach ([$inactive, $inactiveEmployee] as $user) {
            $this->assertSame(302, $this->context->request('GET', '/catalogo/categorias/administrar', [], (int) $user->getKey())->getStatusCode());
        }
        foreach (['POST', 'PATCH', 'DELETE'] as $method) {
            $path = '/catalogo/categorias/administrar'.($method === 'POST' ? '' : '/'.$this->category);
            $this->assertSame(419, $this->context->request($method, $path, [], 1, false)->getStatusCode());
        }
        $this->context->report['permissions'] = ['guest' => 401, 'non_administrator' => 403, 'inactive_user' => 302,
            'inactive_employee' => 302, 'without_csrf' => 419, 'active_administrator' => 200];
    }

    private function atomicity(): void
    {
        $service = app(CategoriaAdministracionService::class);
        $actor = User::with(['empleado', 'rol'])->findOrFail(1);
        $name = 'Atomicidad CAT-'.$this->context->nonce();
        Categoria::created(static function (Categoria $category) use ($name): void {
            if ($category->nombre === $name) {
                throw new RuntimeException('Fallo sintético después del INSERT.');
            }
        });
        try {
            $service->guardar(['nombre' => $name, 'estado' => 'ACTIVO'], $actor);
            $this->fail('Se esperaba un fallo sintético.');
        } catch (RuntimeException $error) {
            $this->assertSame('Fallo sintético después del INSERT.', $error->getMessage());
        } finally {
            Categoria::flushEventListeners();
        }
        $this->assertSame(0, Categoria::where('nombre', $name)->count());
        $lock = 'canito:categorias:'.substr(hash('sha256', $this->context->database()), 0, 32);
        $this->assertSame(1, (int) $this->context->connection()->selectOne('SELECT IS_FREE_LOCK(?) AS free_lock', [$lock])->free_lock);
        $this->assertSame(0, $this->context->connection()->transactionLevel());
    }

    private function concurrency(): void
    {
        $name = 'Concurrente CAT-'.$this->context->nonce();
        $results = $this->context->concurrent('create', [
            ['nombre' => $name, 'estado' => 'ACTIVO'], ['nombre' => strtoupper($name), 'estado' => 'ACTIVO'],
        ]);
        $statuses = array_column($results, 'http_status');
        sort($statuses);
        $this->assertSame([302, 422], $statuses);
        $this->assertNotSame($results[0]['connection_id'], $results[1]['connection_id']);
        $this->assertSame(1, Categoria::where('nombre', $name)->count());
        $winner = array_values(array_filter($results, static fn (array $r): bool => $r['http_status'] === 302))[0];
        $this->assertSame($winner['connection_id'], $winner['lock_owner']);
        $this->context->report['concurrency'] = $results;
    }

    private function screens(): void
    {
        $base = '/catalogo/categorias/administrar';
        $this->context->capture('listado', $this->context->html('GET', $base));
        $this->context->capture('nueva', $this->context->html('GET', $base.'/nueva'));
        $this->context->capture('edicion', $this->context->html('GET', $base.'/'.$this->category.'/editar'));
        $this->assertSame(302, $this->context->html('POST', $base, ['nombre' => '', 'estado' => 'ACTIVO'])->getStatusCode());
        $invalid = $this->context->html('GET', $base.'/nueva');
        $this->assertStringContainsString('El nombre es obligatorio.', $invalid->getContent());
        $this->context->capture('validacion', $invalid);
        $this->assertSame(302, $this->context->html('POST', $base, ['nombre' => 'Dermatología CAT-'.substr($this->context->nonce(), 0, 8), 'estado' => 'ACTIVO'])->getStatusCode());
        $success = $this->context->html('GET', $base);
        $this->assertStringContainsString('Categoría guardada correctamente.', $success->getContent());
        $this->context->capture('exito', $success);
        $newProduct = $this->context->html('GET', '/catalogo/productos/nuevo');
        $editProduct = $this->context->html('GET', '/catalogo/productos/'.$this->product.'/editar');
        foreach ([$newProduct, $editProduct] as $response) {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString($this->name, $response->getContent());
        }
        $this->context->capture('producto_nuevo', $newProduct);
        $this->context->capture('producto_edicion', $editProduct);
        $catalog = $this->context->html('GET', '/catalogo/productos');
        $this->assertStringContainsString('/catalogo/categorias/administrar', $catalog->getContent());
        $this->assertStringContainsString($this->name, $catalog->getContent());
        $this->context->capture('catalogo', $catalog);
    }

    private function integrity(): void
    {
        $this->assertTrue($this->context->verifyOriginalRows());
        $this->context->report['original_59_rows_unchanged'] = true;
        $this->assertSame(0, Producto::whereDoesntHave('categoria')->count());
        $this->assertSame(0, Producto::whereDoesntHave('unidadBase')->count());
        $this->assertSame(1, Categoria::findOrFail($this->category)->productos()->count());
        $snapshot = $this->context->targetSnapshot();
        $this->assertCount(37, $snapshot['tables']);
        $this->assertSame(41, $snapshot['migrations']);
        $this->assertSame('ACTIVO', Categoria::findOrFail($this->category)->estado);
        $this->context->report['check_table'] = $this->context->checkTargetTables();
        $this->assertCount(37, $this->context->report['check_table']);
        $this->assertSame(1, $this->context->verifyTargetIdentity()['read_only']);
        $this->context->report['assertions'] = self::getCount();
    }
}
