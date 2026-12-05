<?php

namespace Tests\Unit;

use App\Services\ConversionPresentacionService;
use App\Services\InventarioFifoService;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class VentaFefoTest extends TestCase
{
    public function test_fefo_orders_expiry_then_receipt_then_numeric_id_and_null_expiry_last(): void
    {
        $lots = [
            ['id_lote' => '1', 'fecha_fifo' => '2026-01-01', 'fecha_vencimiento' => null],
            ['id_lote' => '10', 'fecha_fifo' => '2026-01-02', 'fecha_vencimiento' => '2028-12-31'],
            ['id_lote' => '2', 'fecha_fifo' => '2026-01-02', 'fecha_vencimiento' => '2028-12-31'],
            ['id_lote' => '3', 'fecha_fifo' => '2026-01-01', 'fecha_vencimiento' => '2030-12-31'],
        ];
        $s = app(InventarioFifoService::class);
        $this->assertSame(['2', '10', '3', '1'], array_column($s->ordenar($lots, 'FEFO'), 'id_lote'));
        $this->assertSame(['1', '3', '2', '10'], array_column($s->ordenar($lots, 'FIFO'), 'id_lote'));
    }

    public function test_boxes_blisters_and_units_are_opened_without_changing_base_quantity(): void
    {
        $s = app(InventarioFifoService::class);
        $lots = [$this->lot('1', ['3' => '3', '2' => '0', '1' => '0'])];
        $first = $s->simular($lots, $this->units(), '2', '1', ['2', '3']);
        $this->assertSame([['id_lote' => '1', 'id_unidad_comercial' => '3', 'cantidad' => '1']], $first['aperturas']);
        $second = $s->simular($first['lotes'], $this->units(), '1', '3', ['2', '3']);
        $this->assertSame([['id_lote' => '1', 'id_unidad_comercial' => '2', 'cantidad' => '1']], $second['aperturas']);
        $this->assertSame(['2', '8', '7'], [$second['lotes'][0]['cantidades']['3'], $second['lotes'][0]['cantidades']['2'], $second['lotes'][0]['cantidades']['1']]);
    }

    public function test_reserved_closed_box_is_not_opened_for_a_later_cart_line(): void
    {
        $s = app(InventarioFifoService::class);
        $lots = [$this->lot('1', ['3' => '1', '1' => '0'], '2028-01-01'), $this->lot('2', ['1' => '1', '3' => '0'], '2029-01-01')];
        $box = $s->simular($lots, $this->units(), '3', '1', ['2', '3']);
        $pill = $s->simular($box['lotes'], $this->units(), '1', '1', ['2', '3']);
        $this->assertSame([], $pill['aperturas']);
        $this->assertSame([['id_lote' => '2', 'cantidad' => '1']], $pill['asignaciones']);
    }

    public function test_factor_one_box_is_physically_distinct_from_base_ampoule(): void
    {
        $units = ['1' => ['factor' => '1', 'destino' => null], '2' => ['factor' => '1', 'destino' => '1']];
        $plan = app(InventarioFifoService::class)->simular([$this->lot('7', ['1' => '0', '2' => '2'])], $units, '1', '1', ['2']);
        $this->assertSame([['id_lote' => '7', 'id_unidad_comercial' => '2', 'cantidad' => '1']], $plan['aperturas']);
        $this->assertSame('1', $plan['lotes'][0]['cantidades']['2']);
        $this->assertSame('0', $plan['lotes'][0]['cantidades']['1']);
    }

    public function test_boxes_of_bottles_only_yield_complete_bottles(): void
    {
        $units = ['1' => ['factor' => '1', 'destino' => null], '2' => ['factor' => '12', 'destino' => '1']];
        $plan = app(InventarioFifoService::class)->simular([$this->lot('1', ['1' => '0', '2' => '3'])], $units, '1', '2', ['2']);
        $this->assertSame('2', $plan['lotes'][0]['cantidades']['2']);
        $this->assertSame('10', $plan['lotes'][0]['cantidades']['1']);
    }

    #[TestWith(['not_approved'])]
    #[TestWith(['cannot_repackage'])]
    #[TestWith(['insufficient'])]
    public function test_unavailable_or_unapproved_physical_stock_is_rejected(string $case): void
    {
        $lots = [$this->lot('1', $case === 'cannot_repackage' ? ['1' => '200', '2' => '0', '3' => '0'] : ['1' => '0', '2' => '0', '3' => '1'])];
        $this->expectException(ValidationException::class);
        app(InventarioFifoService::class)->planificarAperturas($lots, $this->units(), $case === 'cannot_repackage' ? '3' : '1', $case === 'insufficient' ? '101' : '1', $case === 'not_approved' ? [] : ['2', '3']);
    }

    #[TestWith(['1', '100', '1'])]
    #[TestWith(['100', '100', '1'])]
    #[TestWith(['101', '100', '2'])]
    #[TestWith(['18446744073709551615', '1', '18446744073709551615'])]
    public function test_whole_container_count_uses_integer_ceiling(string $need, string $ratio, string $expected): void
    {
        $this->assertSame($expected, app(ConversionPresentacionService::class)->presentacionesParaCubrir($need, $ratio));
    }

    private function units(): array
    {
        return ['1' => ['factor' => '1', 'destino' => null], '2' => ['factor' => '10', 'destino' => '1'], '3' => ['factor' => '100', 'destino' => '2']];
    }

    private function lot(string $id, array $stocks, ?string $expiry = '2028-01-01'): array
    {
        return ['id_lote' => $id, 'fecha_fifo' => '2026-01-01 00:00:00', 'fecha_vencimiento' => $expiry, 'cantidades' => $stocks];
    }
}
