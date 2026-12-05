<?php

namespace Tests\Unit;

use App\Services\InventarioFifoService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InventarioFifoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (): MySqlConnection => new MySqlConnection(static fn () => throw new LogicException('FIFO offline no permite abrir PDO.'), ':memory:', '', ['name' => 'sqlite']));
    }

    public function test_fifo_orders_by_receipt_not_expiration_and_splits_lots_exactly(): void
    {
        $lotes = [
            $this->lote('2', '2026-11-02 12:00:00', '7') + ['vencimiento' => '2027-01-01'],
            $this->lote('1', '2026-11-01 12:00:00', '5') + ['vencimiento' => '2029-01-01'],
        ];
        $this->assertSame([['id_lote' => '1', 'cantidad' => '5'], ['id_lote' => '2', 'cantidad' => '3']], app(InventarioFifoService::class)->planificar($lotes, '8'));
    }

    public function test_equal_receipt_dates_use_numeric_primary_key_order(): void
    {
        $lotes = [$this->lote('10', '2026-11-01 12:00:00', '2'), $this->lote('9', '2026-11-01 12:00:00', '2')];
        $this->assertSame([['id_lote' => '9', 'cantidad' => '2']], app(InventarioFifoService::class)->planificar($lotes, '2'));
    }

    public function test_an_old_sealed_box_cannot_be_silently_skipped_in_favour_of_a_new_lot(): void
    {
        $lotes = [$this->lote('1', '2026-11-01 12:00:00', '0', true), $this->lote('2', '2026-11-02 12:00:00', '20')];
        $this->expectException(ValidationException::class);
        app(InventarioFifoService::class)->planificar($lotes, '1');
    }

    public function test_partial_units_and_unopened_containers_require_opening_before_later_lots(): void
    {
        $lotes = [$this->lote('1', '2026-11-01 12:00:00', '2', true), $this->lote('2', '2026-11-02 12:00:00', '20')];
        $this->expectException(ValidationException::class);
        app(InventarioFifoService::class)->planificar($lotes, '3');
    }

    public function test_an_old_lot_without_requested_or_convertible_stock_is_skipped(): void
    {
        $this->assertSame([['id_lote' => '2', 'cantidad' => '1']], app(InventarioFifoService::class)->planificar([
            $this->lote('1', null, '0'), $this->lote('2', '2026-11-02 12:00:00', '2'),
        ], '1'));
    }

    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['1.1'])]
    public function test_invalid_quantities_are_rejected(string $cantidad): void
    {
        $this->expectException(ValidationException::class);
        app(InventarioFifoService::class)->planificar([$this->lote('1', '2026-11-01 12:00:00', '2')], $cantidad);
    }

    public function test_missing_origin_with_stock_stops_fifo(): void
    {
        $this->expectException(ValidationException::class);
        app(InventarioFifoService::class)->planificar([$this->lote('1', null, '2')], '1');
    }

    public function test_insufficient_stock_does_not_return_a_partial_plan(): void
    {
        $this->expectException(ValidationException::class);
        app(InventarioFifoService::class)->planificar([$this->lote('1', '2026-11-01 12:00:00', '2')], '3');
    }

    public function test_unsigned_stock_above_php_int_max_is_compared_exactly(): void
    {
        $this->assertSame([['id_lote' => '1', 'cantidad' => '2']], app(InventarioFifoService::class)->planificar([
            $this->lote('1', '2026-11-01 12:00:00', '18446744073709551615'),
        ], '2'));
    }

    public function test_sql_receipt_expression_uses_documented_origin_and_stable_tie_breaker(): void
    {
        $sql = app(InventarioFifoService::class)->consultaLotes(7)->toSql();
        $this->assertStringContainsString('MIN(m.fecha)', $sql);
        $this->assertStringContainsString('INVENTARIO_INICIAL', $sql);
        $this->assertStringContainsString('detalle_compra', $sql);
        $this->assertStringContainsString('order by fecha_ingreso_fifo IS NOT NULL', $sql);
        $this->assertStringNotContainsString('order by fecha_vencimiento', $sql);
        $this->assertStringContainsString('id_lote', $sql);
    }

    private function lote(string $id, ?string $fecha, string $cantidad, bool $apertura = false): array
    {
        return ['id_lote' => $id, 'fecha_fifo' => $fecha, 'cantidad' => $cantidad, 'pendiente_apertura' => $apertura];
    }
}
