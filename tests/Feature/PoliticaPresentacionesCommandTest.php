<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\PoliticaPresentacionAlmacenService;
use App\Services\PoliticaPresentacionAprobacionService;
use App\Services\PoliticaPresentacionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Mockery;
use Tests\TestCase;

/** php artisan presentaciones:politica: informa, pregunta y guarda las aprobaciones en su archivo; la base de datos solo se lee. */
class PoliticaPresentacionesCommandTest extends TestCase
{
    private const IDENTIDAD = ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'farmacia', 'server_id' => 1];

    private const ENVASES = ['omitir', 'tableta', 'capsula', 'ampolla', 'vial', 'frasco', 'tubo', 'envase'];

    private string $directorio;

    private PoliticaPresentacionAlmacenService $almacen;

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
        config(['presentaciones' => ['version' => '1.0.0', 'entornos' => []]]);
        $this->almacen = new PoliticaPresentacionAlmacenService($this->app['config'], $this->archivo());
        $this->app->instance(PoliticaPresentacionAlmacenService::class, $this->almacen);

        // La regla real se prueba en PoliticaPresentacionAprobacionTest; aquí basta con leer lo que tiene el almacén.
        $politica = Mockery::mock(PoliticaPresentacionService::class);
        $politica->shouldReceive('clasificacion')->andReturnUsing(function (Producto $producto, UnidadComercial $unidad): ?array {
            $vigente = $this->almacen->leer();
            $entorno = $vigente['entornos'][0] ?? [];
            $regla = $entorno['productos'][$producto->getKey()]['presentaciones'][$unidad->getKey()] ?? null;
            if (! is_array($regla) || $regla['factor_conversion_base'] !== (string) $unidad->factor_conversion_base) {
                return null;
            }

            return ['version' => $vigente['version'], 'tipo_envase_primario' => $entorno['productos'][$producto->getKey()]['tipo_envase_primario'],
                'operaciones' => $regla['operaciones'], 'permite_fraccionamiento' => $regla['permite_fraccionamiento']];
        });
        $servicio = Mockery::mock(PoliticaPresentacionAprobacionService::class, [$politica, $this->almacen])->makePartial();
        $servicio->shouldReceive('identidad')->andReturn(self::IDENTIDAD);
        $this->app->instance(PoliticaPresentacionAprobacionService::class, $servicio);

        DB::listen(fn (QueryExecuted $consulta) => $this->consultas[] = $consulta->sql);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directorio.'/*') ?: [] as $archivo) {
            unlink($archivo);
        }
        @rmdir($this->directorio);
        parent::tearDown();
    }

    public function test_the_report_lists_active_products_and_never_writes(): void
    {
        $this->artisan('presentaciones:politica')
            ->expectsOutputToContain('Instalación: 127.0.0.1:3306 · base farmacia · server_id 1')
            ->expectsOutputToContain('Aprobaciones: config/presentaciones.php (hasta la primera aprobación) · versión 1.0.0')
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

        $this->assertDirectoryDoesNotExist($this->directorio);
        $this->assertSoloLecturas();
    }

    public function test_approval_saves_the_real_ids_of_this_installation_and_applies_them_at_once(): void
    {
        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsChoice('Tipo de envase primario', 'tableta', self::ENVASES)
            ->expectsQuestion('Operaciones de "Unidad" (unidad base)', 'solo venta')
            ->expectsQuestion('Operaciones de "Blíster x10" (10 unidades base · se abre en Unidad)', 'compra y venta')
            ->expectsQuestion('Operaciones de "Caja x100" (100 unidades base · se abre en Blíster x10)', 'solo compra')
            ->expectsOutputToContain('No tiene unidad base registrada')
            ->expectsConfirmation('¿Guardar estas aprobaciones?', 'yes')
            ->expectsOutputToContain('Aprobaciones guardadas (versión 1.0.1). Ya se aplican en el sistema.')
            ->expectsOutputToContain('3 aprobadas · 2 pendientes · 0 desactualizadas')
            ->expectsOutputToContain('Siguiente paso: en Catálogo')
            ->doesntExpectOutputToContain('config:cache')
            ->assertSuccessful();

        $this->assertSame(['version' => '1.0.1', 'entornos' => [self::IDENTIDAD + ['productos' => [1 => [
            'id_forma_farmaceutica' => 3, 'id_unidad_base' => 10, 'tipo_envase_primario' => 'tableta', 'presentaciones' => [
                10 => ['operaciones' => ['venta'], 'permite_fraccionamiento' => false, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null],
                11 => ['operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 10],
                12 => ['operaciones' => ['compra'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '100', 'id_unidad_fraccionamiento' => 11],
            ],
        ]]]]], $this->leerArchivo());
        $this->assertSame([$this->archivo(), $this->archivo().'.lock'], glob($this->directorio.'/*'));
        $this->assertSoloLecturas();

        $this->artisan('presentaciones:politica')
            ->expectsOutputToContain('Aprobaciones: '.$this->archivo().' · versión 1.0.1')
            ->expectsOutputToContain('3 aprobadas · 2 pendientes · 0 desactualizadas')
            ->assertSuccessful();
    }

    public function test_approvals_from_the_configuration_are_kept_and_only_new_presentations_are_asked(): void
    {
        $paracetamol = [1 => ['id_forma_farmaceutica' => 3, 'id_unidad_base' => 10, 'tipo_envase_primario' => 'tableta', 'presentaciones' => [
            10 => ['operaciones' => ['venta'], 'permite_fraccionamiento' => false, 'factor_conversion_base' => '1', 'id_unidad_fraccionamiento' => null],
            11 => ['operaciones' => ['compra', 'venta'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => 10],
            12 => ['operaciones' => ['compra'], 'permite_fraccionamiento' => true, 'factor_conversion_base' => '100', 'id_unidad_fraccionamiento' => 11],
        ]]];
        config(['presentaciones' => ['version' => '1.0.1', 'entornos' => [self::IDENTIDAD + ['productos' => $paracetamol]]]]);
        DB::table('unidad_comercial')->where('id_producto', 4)->delete();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'compra y venta')
            ->expectsConfirmation('¿Guardar estas aprobaciones?', 'yes')
            ->expectsOutputToContain('Aprobaciones guardadas (versión 1.0.2).')
            ->expectsOutputToContain('4 aprobadas · 0 pendientes · 0 desactualizadas')
            ->assertSuccessful();

        $politica = $this->leerArchivo();
        $this->assertSame('1.0.2', $politica['version']);
        $this->assertSame([1, 2], array_keys($politica['entornos'][0]['productos']));
        $this->assertSame($paracetamol[1], $politica['entornos'][0]['productos'][1]);
        $this->assertSame('frasco', $politica['entornos'][0]['productos'][2]['tipo_envase_primario']);
        $antes = hash_file('sha256', $this->archivo());

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsOutputToContain('No hay presentaciones pendientes por aprobar. El archivo no cambió.')
            ->assertSuccessful();

        $this->artisan('presentaciones:politica --aprobar --revisar')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'compra y venta')
            ->expectsChoice('Tipo de envase primario', 'tableta', self::ENVASES)
            ->expectsQuestion('Operaciones de "Unidad" (unidad base)', 'solo venta')
            ->expectsQuestion('Operaciones de "Blíster x10" (10 unidades base · se abre en Unidad)', 'compra y venta')
            ->expectsQuestion('Operaciones de "Caja x100" (100 unidades base · se abre en Blíster x10)', 'solo compra')
            ->expectsOutputToContain('Las respuestas coinciden con la política actual. El archivo no cambió.')
            ->assertSuccessful();
        $this->assertSame($antes, hash_file('sha256', $this->archivo()));
    }

    public function test_a_changed_package_is_reported_as_stale_and_asked_again(): void
    {
        $this->preparar(json_encode(['version' => '1.0.4', 'entornos' => [self::IDENTIDAD + ['productos' => [2 => [
            'id_forma_farmaceutica' => 4, 'id_unidad_base' => 20, 'tipo_envase_primario' => 'frasco', 'presentaciones' => [
                20 => ['operaciones' => ['venta'], 'permite_fraccionamiento' => false, 'factor_conversion_base' => '2', 'id_unidad_fraccionamiento' => null],
            ],
        ]]]]], JSON_THROW_ON_ERROR));

        $this->artisan('presentaciones:politica')
            ->expectsOutputToContain('Aprobaciones: '.$this->archivo().' · versión 1.0.4')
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
            ->expectsConfirmation('¿Guardar estas aprobaciones?', 'yes')
            ->expectsOutputToContain('Aprobaciones guardadas (versión 1.0.5).')
            ->assertSuccessful();
        $this->assertSame('1', $this->leerArchivo()['entornos'][0]['productos'][2]['presentaciones'][20]['factor_conversion_base']);
    }

    public function test_cancelling_or_running_without_answers_saves_nothing(): void
    {
        $this->artisan('presentaciones:politica --aprobar --no-interaction')
            ->expectsOutputToContain('--aprobar necesita que respondas preguntas')
            ->assertFailed();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'compra y venta')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsConfirmation('¿Guardar estas aprobaciones?', 'no')
            ->expectsOutputToContain('Cancelado. El archivo no cambió.')
            ->assertSuccessful();

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsOutputToContain('No aprobaste ningún producto. El archivo no cambió.')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($this->directorio);
        $this->assertSoloLecturas();
    }

    public function test_a_damaged_file_is_reported_and_never_overwritten(): void
    {
        Log::shouldReceive('error')->atLeast()->once()->with('El archivo de aprobaciones de presentaciones no es válido; ninguna presentación queda aprobada.');
        $this->preparar('{"version": "1.0.3", "entornos": {');

        $this->artisan('presentaciones:politica --aprobar')
            ->expectsOutputToContain('El archivo de aprobaciones está dañado: ninguna presentación queda aprobada hasta restaurarlo desde un respaldo.')
            ->expectsOutputToContain('0 aprobadas · 5 pendientes · 0 desactualizadas')
            ->expectsChoice('Tipo de envase primario', 'frasco', self::ENVASES)
            ->expectsQuestion('Operaciones de "Frasco 60 mL" (unidad base)', 'compra y venta')
            ->expectsChoice('Tipo de envase primario', 'omitir', self::ENVASES)
            ->expectsConfirmation('¿Guardar estas aprobaciones?', 'yes')
            ->expectsOutputToContain('El archivo de aprobaciones está dañado. Restáuralo antes de aprobar presentaciones.')
            ->assertFailed();

        $this->assertSame('{"version": "1.0.3", "entornos": {', file_get_contents($this->archivo()));
    }

    private function archivo(): string
    {
        return $this->directorio.'/politica-presentaciones.json';
    }

    private function preparar(string $contenido): void
    {
        mkdir($this->directorio);
        file_put_contents($this->archivo(), $contenido);
    }

    /** @return array<string, mixed> */
    private function leerArchivo(): array
    {
        return json_decode((string) file_get_contents($this->archivo()), true, 32, JSON_THROW_ON_ERROR);
    }

    private function assertSoloLecturas(): void
    {
        $escrituras = array_filter($this->consultas, static fn (string $sql): bool => preg_match('/\A\s*select\b/i', $sql) !== 1);
        $this->assertNotEmpty($this->consultas);
        $this->assertSame([], array_values($escrituras));
    }
}
