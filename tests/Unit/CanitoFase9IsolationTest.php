<?php

namespace Tests\Unit;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\InventarioMatrizService;
use App\Services\PoliticaPresentacionService;
use App\Services\UnidadComercialHistorialService;
use App\Support\CanitoFase4Database;
use App\Support\CanitoFase9Database;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class CanitoFase9IsolationTest extends TestCase
{
    #[TestWith([3306, 'farmacia_recuperacion_20991201_010101'])]
    #[TestWith([3316, 'farmacia_recuperacion_20991201_010101'])]
    #[TestWith([3317, CanitoFase4Database::SOURCE])]
    #[TestWith([3317, CanitoFase4Database::PHASE4_COPY])]
    #[TestWith([3317, CanitoFase4Database::PHASE5_COPY])]
    #[TestWith([3317, CanitoFase4Database::PHASE6_COPY])]
    #[TestWith([3317, CanitoFase4Database::PHASE7_COPY])]
    #[TestWith([3317, CanitoFase4Database::PHASE8_COPY])]
    public function test_existing_copies_and_other_servers_are_rejected_before_pdo(int $port, string $database): void
    {
        $this->expectException(RuntimeException::class);
        new CanitoFase9Database(['host' => '127.0.0.1', 'port' => $port, 'database' => $database, 'username' => 'root',
            'password' => 'OFFLINE_ONLY', 'nonce' => str_repeat('a', 32), 'expected_pid' => 45]);
    }

    public function test_evidence_redacts_csrf_values_without_removing_form_fields(): void
    {
        $html = '<input type="hidden" name="_token" value="FAKE_PRIVATE_TOKEN"><meta name="csrf-token" content="ANOTHER_FAKE_TOKEN"><input name="cantidad" value="3">';
        $redacted = CanitoFase9Database::redactEvidenceHtml($html);
        $this->assertStringNotContainsString('FAKE_PRIVATE_TOKEN', $redacted);
        $this->assertStringNotContainsString('ANOTHER_FAKE_TOKEN', $redacted);
        $this->assertStringContainsString('name="_token" value="REDACTED"', $redacted);
        $this->assertStringContainsString('name="cantidad" value="3"', $redacted);
    }

    public function test_closure_initializes_the_existing_connection_before_reading_target_snapshot(): void
    {
        $database = 'farmacia_recuperacion_20991201_010101';
        $context = \Mockery::mock(CanitoFase9Database::class, [['host' => '127.0.0.1', 'port' => 3317, 'database' => $database,
            'username' => 'root', 'password' => 'OFFLINE_ONLY', 'nonce' => str_repeat('b', 32), 'expected_pid' => 55]])->makePartial()->shouldAllowMockingProtectedMethods();
        $baseline = ['database_retained' => $database, 'phase' => 9, 'active_case' => 'navegacion_seguridad_y_capturas_html_reales',
            'failure' => ['class' => 'PHPUnit\\Framework\\ExpectationFailedException', 'assertion' => 'Failed asserting that 200 is identical to 401.'],
            'target_after' => ['tables' => []], 'cases' => []];
        foreach (['other_preserved_before', 'phase4_preserved_before', 'phase5_preserved_before', 'phase6_preserved_before', 'phase7_preserved_before', 'source_before'] as $key) {
            $baseline[$key] = [];
        }
        $context->shouldReceive('snapshotPreservedDatabase')->times(6)->andReturn([]);
        $context->shouldReceive('bootApplication')->once()->ordered()->andReturn($this->app);
        $context->shouldReceive('targetSnapshot')->once()->ordered()->andReturn(['tables' => []]);
        $context->openReadOnlyClosure($baseline);
        $this->assertSame('VERIFYING_READ_ONLY_CLOSURE', $context->report['status']);
    }

    #[TestWith(['INSERT INTO venta (estado) VALUES (?)'])]
    #[TestWith(['UPDATE existencia_presentacion SET cantidad=0'])]
    #[TestWith(['DELETE FROM venta'])]
    #[TestWith(['CREATE TABLE otra (id INT)'])]
    public function test_final_closure_rejects_every_write(string $sql): void
    {
        $this->expectException(RuntimeException::class);
        CanitoFase9Database::assertReadOnlyClosureSql($sql);
    }

    #[TestWith(['approved'])]
    #[TestWith(['missing_policy'])]
    #[TestWith(['wrong_operation'])]
    #[TestWith(['incomplete_matrix'])]
    public function test_explicit_activation_keeps_policy_and_matrix_guards(string $case): void
    {
        $product = (new Producto)->newFromBuilder(['id_producto' => '7', 'estado' => 'ACTIVO']);
        $base = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => '1', 'id_producto' => '7', 'es_unidad_base' => 1]);
        $unit = (new UnidadComercial)->newFromBuilder(['id_unidad_comercial' => '2', 'id_producto' => '7', 'es_unidad_base' => 0,
            'factor_conversion_base' => '10', 'id_unidad_fraccionamiento' => '1', 'estado' => 'INACTIVO', 'habilitada_compra' => 0, 'habilitada_venta' => 0]);
        $proposed = clone $unit;
        $proposed->estado = 'ACTIVO';
        $proposed->habilitada_venta = true;
        $this->mock(PoliticaPresentacionService::class)->shouldReceive('clasificacion')->once()->andReturn($case === 'missing_policy' ? null
            : ['operaciones' => $case === 'wrong_operation' ? ['compra'] : ['venta']]);
        $matrix = $this->mock(InventarioMatrizService::class);
        if (in_array($case, ['missing_policy', 'wrong_operation'], true)) {
            $matrix->shouldNotReceive('verificarCompleta');
        } elseif ($case === 'incomplete_matrix') {
            $matrix->shouldReceive('verificarCompleta')->once()->with($product, true)->andThrow(ValidationException::withMessages(['inventario' => 'Matriz incompleta']));
        } else {
            $matrix->shouldReceive('verificarCompleta')->once()->with($product, true);
        }
        if ($case !== 'approved') {
            $this->expectException(ValidationException::class);
        }
        app(UnidadComercialHistorialService::class)->validarCambios($product, $unit, $proposed, [$base, $unit]);
        $this->assertSame('INACTIVO', $unit->estado);
        $this->assertFalse($unit->habilitada_venta);
    }
}
