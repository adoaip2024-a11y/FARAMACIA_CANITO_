<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionArchivoService;
use App\Services\PoliticaPresentacionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use Tests\TestCase;

/** php artisan presentaciones:politica: informa, pregunta y escribe el archivo; la base de datos solo se lee. */
class PoliticaPresentacionesCommandTest extends TestCase
{
    private const IDENTIDAD = ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'farmacia', 'server_id' => 1];

    private const ENVASES = ['omitir', 'tableta', 'capsula', 'ampolla', 'vial', 'frasco', 'tubo', 'envase'];

    private string $directorio;

    /** @var list<string> */
    private array $consultas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('La política de presentaciones se prueba exclusivamente en SQLite en memoria.');
        }
        $schema = $connection->getSchemaBuilder();
        $schema->create('producto', static function (Blueprint $table): void {
            $table->id('id_producto');
            $table->string('nombre');
            $table->string('concentracion');
            $table->string('estado');
            $table->unsignedBigInteger('id_forma_farmaceutica');
        });
        $schema->create('unidad_comercial', static function (Blueprint $table): void {
            $table->id('id_unidad_comercial');
            $table->foreignId('id_producto')->constrained('producto', 'id_producto');
            $table->string('nombre');
            $table->string('estado');
            $table->boolean('es_unidad_base');
            $table->unsignedBigInteger('factor_conversion_base');
            $table->unsignedBigInteger('id_unidad_fraccionamiento')->nullable();
            $table->boolean('habilitada_compra');
            $table->boolean('habilitada_venta');
        });
        DB::table('producto')->insert([
            ['id_producto' => 1, 'nombre' => 'Paracetamol', 'concentracion' => '500 mg', 'estado' => 'ACTIVO', 'id_forma_farmaceutica' => 3],
            ['id_producto' => 2, 'nombre' => 'Amoxicilina', 'concentracion' => '250 mg/5 mL', 'estado' => 'ACTIVO', 'id_forma_farmaceutica' => 4],
            ['id_producto' => 3, 'nombre' => 'Zinc', 'concentracion' => '20 mg', 'estado' => 'INACTIVO', 'id_forma_farmaceutica' => 3],
            ['id_producto' => 4, 'nombre' => 'Vitamina C', 'concentracion' => '1 g', 'estado' => 'ACTIVO', 'id_forma_farmaceutica' => 3],
        ]);
        $unidad = static fn (int $id, int $producto, string $nombre, bool $base, int $factor, ?int $destino, string $estado = 'INACTIVO'): array => [
            'id_unidad_comercial' => $id, 'id_producto' => $producto, 'nombre' => $nombre, 'estado' => $estado, 'es_unidad_base' => $base,
            'factor_conversion_base' => $factor, 'id_unidad_fraccionamiento' => $destino, 'habilitada_compra' => false, 'habilitada_venta' => false,
        ];
        DB::table('unidad_comercial')->insert([
            $unidad(10, 1, 'Unidad', true, 1, null, 'ACTIVO'),
            $unidad(11, 1, 'Blíster x10', false, 10, 10),
            $unidad(12, 1, 'Caja x100', false, 100, 11),
            $unidad(20, 2, 'Frasco 60 mL', true, 1, null, 'ACTIVO'),
            $unidad(30, 3, 'Unidad', true, 1, null, 'ACTIVO'),
            $unidad(40, 4, 'Sobre', false, 1, null),
        ]);

        $this->directorio = sys_get_temp_dir().'/politica-comando-'.bin2hex(random_bytes(6));
        mkdir($this->directorio);
        copy(base_path('config/presentaciones.php'), $this->archivo());

        // La regla real se prueba en PoliticaPresentacionArchivoTest; aquí basta con leer lo escrito en el archivo.
        $politica = Mockery::mock(PoliticaPresentacionService::class);
        $politica->shouldReceive('clasificacion')->andReturnUsing(static function (Producto $producto, UnidadComercial $unidad): ?array {
            $entorno = config('presentaciones.entornos.0');
            $regla = $entorno['productos'][$producto->getKey()]['presentaciones'][$unidad->getKey()] ?? null;
            if (! is_array($regla) || $regla['factor_conversion_base'] !== (string) $unidad->factor_conversion_base) {
                return null;
            }

            return ['version' => config('presentaciones.version'), 'tipo_envase_primario' => $entorno['productos'][$producto->getKey()]['tipo_envase_primario'],
                'operaciones' => $regla['operaciones'], 'permite_fraccionamiento' => $regla['permite_fraccionamiento']];
        });
        $servicio = Mockery::mock(PoliticaPresentacionArchivoService::class, [$politica, $this->app['config'], $this->archivo()])->makePartial();
        $servicio->shouldReceive('identidad')->andReturn(self::IDENTIDAD);
        $this->app->instance(PoliticaPresentacionArchivoService::class, $servicio);

        DB::listen(fn (QueryExecuted $consulta) => $this->consultas[] = $consulta->sql);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directorio.'/*') ?: [] as $archivo) {
            unlink($archivo);
        }
        rmdir($this->directorio);
        parent::tearDown();
    }

    public function test_the_report_lists_active_products_and_never_writes(): void
    {
        $antes = hash_file('sha256', $this->archivo());

        $this->artisan('presentaciones:politica')
            ->expectsOutputToContain('Instalación: 127.0.0.1:3306 · base farmacia · server_id 1')
            ->expectsOutputToContain('versión 1.0.0')
            ->expectsTable(['Producto', 'Presentación', 'Contenido', 'Política', 'Catálogo'], [
                ['Amoxicilina 250 mg/5 mL (#2)', 'Frasco 60 mL (#20)', 'unidad base', 'pendiente', 'ACTIVO'],
                ['Paracetamol 500 mg (#1)', 'Unidad (#10)', 'unidad base', 'pendiente', 'ACTIVO'],
                ['', 'Blíster x10 (#11)', '10 unidades base · se abre en Unidad', 'pendiente', 'INACTIVO'],
                ['', 'Caja x100 (#12)', '100 unidades base · se abre en Blíster x10', 'pendiente', 'INACTIVO'],
                ['Vitamina C 1 g (#4)', 'Sobre (#40)', '1 unidades base', 'pendiente', 'INACTIVO'],
            ])
            ->expectsOutputToContain('0 aprobadas · 5 pendientes · 0 desactualizadas')
            ->expectsOutputToContain('php artisan presentaciones:politica --aprobar')
            ->assertSuccessful();

        $this->assertSame($antes, hash_file('sha256', $this->archivo()));
        $this->assertSoloLecturas();
    }

    public function test_approval_writes_the_real_ids_of_this_installation(): void
    {
        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsChoice('Tipo de envase primario', 'tableta', self::ENVASES)
            ->expectsQuestion('Operaciones de "Unidad" (unidad base)', 'solo venta')
            ->expectsQuestion('Operaciones de "Blíster x10" (10 unidades base · se abre en Unidad)', 'compra y venta')
            ->expectsQuestion('Operaciones de "Caja x100" (100 unidades base · se abre en Blíster x10)', 'solo compra')
            ->expectsOutputToContain('No tiene unidad base registrada')
            ->expectsConfirmation('¿Escribir config/presentaciones.php con la versión 1.0.1?', 'yes')
            ->expectsOutputToContain('Política 1.0.1 guardada en config/presentaciones.php.')
            ->expectsOutputToContain('3 aprobadas · 2 pendientes · 0 desactualizadas')
            ->expectsOutputToContain('Siguiente paso: en Catálogo')
            ->assertSuccessful();

        $this->assertSame(['version' => '1.0.1', 'entornos' => [self::IDENTIDAD + ['productos' => [1 => [
            'id_forma_farmaceutica' => 3, 'id_unidad_base' => 10, 'tipo_envase_primario' => 'tableta', 'presentaciones' => [
                10 => ['operaciones' => ['venta'], 'permite_fraccionamiento' => false, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null],
                11 => ['operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 10],
                12 => ['operaciones' => ['compra'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '100', 'id_unidad_fraccionamiento' => 11],
            ],
        ]]]]], require $this->archivo());
        $this->assertStringContainsString('// Paracetamol 500 mg', (string) file_get_contents($this->archivo()));
        $this->assertSoloLecturas();
    }

    public function test_a_later_run_only_asks_for_new_presentations_and_keeps_earlier_approvals(): void
    {
        $paracetamol = [1 => ['id_forma_farmaceutica' => 3, 'id_unidad_base' => 10, 'tipo_envase_primario' => 'tableta', 'presentaciones' => [
            10 => ['operaciones' => ['venta'], 'permite_fraccionamiento' => false, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null],
            11 => ['operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 10],
            12 => ['operaciones' => ['compra'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '100', 'id_unidad_fraccionamiento' => 11],
        ]]];
        $this->guardar(['version' => '1.0.1', 'entornos' => [self::IDENTIDAD + ['productos' => $paracetamol]]]);
        DB::table('unidad_comercial')->where('id_producto', 4)->delete();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'compra y venta')
            ->expectsConfirmation('¿Escribir config/presentaciones.php con la versión 1.0.2?', 'yes')
            ->expectsOutputToContain('4 aprobadas · 0 pendientes · 0 desactualizadas')
            ->assertSuccessful();

        $politica = require $this->archivo();
        $this->assertSame('1.0.2', $politica['version']);
        $this->assertSame([1, 2], array_keys($politica['entornos'][0]['productos']));
        $this->assertSame($paracetamol[1], $politica['entornos'][0]['productos'][1]);
        $this->assertSame('frasco', $politica['entornos'][0]['productos'][2]['tipo_envase_primario']);

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsOutputToContain('No hay presentaciones pendientes por aprobar. El archivo no cambió.')
            ->assertSuccessful();
        $this->assertSame('1.0.2', (require $this->archivo())['version']);
    }

    public function test_a_changed_package_is_reported_as_stale_and_asked_again(): void
    {
        $this->guardar(['version' => '1.0.4', 'entornos' => [self::IDENTIDAD + ['productos' => [2 => [
            'id_forma_farmaceutica' => 4, 'id_unidad_base' => 20, 'tipo_envase_primario' => 'frasco', 'presentaciones' => [
                20 => ['operaciones' => ['venta'], 'permite_fraccionamiento' => false, 'factor_conversion_base' => '2', 'id_unidad_fraccionamiento' => null],
            ],
        ]]]]]);

        $this->artisan('presentaciones:politica')
            ->expectsTable(['Producto', 'Presentación', 'Contenido', 'Política', 'Catálogo'], [
                ['Amoxicilina 250 mg/5 mL (#2)', 'Frasco 60 mL (#20)', 'unidad base', 'desactualizada: vuelve a aprobarla', 'ACTIVO'],
                ['Paracetamol 500 mg (#1)', 'Unidad (#10)', 'unidad base', 'pendiente', 'ACTIVO'],
                ['', 'Blíster x10 (#11)', '10 unidades base · se abre en Unidad', 'pendiente', 'INACTIVO'],
                ['', 'Caja x100 (#12)', '100 unidades base · se abre en Blíster x10', 'pendiente', 'INACTIVO'],
                ['Vitamina C 1 g (#4)', 'Sobre (#40)', '1 unidades base', 'pendiente', 'INACTIVO'],
            ])
            ->assertSuccessful();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'solo venta')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsConfirmation('¿Escribir config/presentaciones.php con la versión 1.0.5?', 'yes')
            ->assertSuccessful();
        $this->assertSame('1', (require $this->archivo())['entornos'][0]['productos'][2]['presentaciones'][20]['factor_conversion_base']);
    }

    public function test_cancelling_or_running_without_answers_leaves_the_file_untouched(): void
    {
        $antes = hash_file('sha256', $this->archivo());

        $this->artisan('presentaciones:politica --aprobar --no-interaction')
            ->expectsOutputToContain('--aprobar necesita que respondas preguntas')
            ->assertFailed();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'compra y venta')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsConfirmation('¿Escribir config/presentaciones.php con la versión 1.0.1?', 'no')
            ->expectsOutputToContain('Cancelado. El archivo no cambió.')
            ->assertSuccessful();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsOutputToContain('No aprobaste ningún producto. El archivo no cambió.')
            ->assertSuccessful();

        $this->assertSame($antes, hash_file('sha256', $this->archivo()));
        $this->assertFileDoesNotExist($this->archivo().'.tmp');
        $this->assertSoloLecturas();
    }

    private function archivo(): string
    {
        return $this->directorio.'/presentaciones.php';
    }

    /** @param array{version: string, entornos: list<array<string, mixed>>} $politica */
    private function guardar(array $politica): void
    {
        $this->app->make(PoliticaPresentacionArchivoService::class)->escribir($politica);
    }

    private function assertSoloLecturas(): void
    {
        $escrituras = array_filter($this->consultas, static fn (string $sql): bool => preg_match('/\A\s*select\b/i', $sql) !== 1);
        $this->assertNotEmpty($this->consultas);
        $this->assertSame([], array_values($escrituras));
    }
}
