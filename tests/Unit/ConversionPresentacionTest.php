<?php

namespace Tests\Unit;

use App\Models\Producto;
use App\Models\UnidadComercial;
use App\Services\ConversionPresentacionService;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ConversionPresentacionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('sqlite');
        DB::extend('sqlite', static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
            static fn () => throw new LogicException('PDO está prohibido en las pruebas de conversiones.'),
            ':memory:', '', ['driver' => 'mysql', 'name' => $name],
        ));
    }

    /** @return iterable<string, array{mixed}> */
    public static function enterosInvalidos(): iterable
    {
        foreach ([0, -1, '1.5', 1.0, '1e3', '01', ' 1', '+1', true, null, '', [], '18446744073709551616', str_repeat('9', 200)] as $index => $valor) {
            yield 'caso '.$index => [$valor];
        }
    }

    #[DataProvider('enterosInvalidos')]
    public function test_factors_reject_inexact_or_invalid_values(mixed $valor): void
    {
        $this->expectException(ValidationException::class);
        (new ConversionPresentacionService)->entero($valor);
    }

    #[TestWith(['3', '100', '300'])]
    #[TestWith(['0', '100', '0'])]
    #[TestWith(['9223372036854775808', '1', '9223372036854775808'])]
    #[TestWith(['18446744073709551615', '1', '18446744073709551615'])]
    public function test_base_conversion_preserves_the_full_unsigned_range(string $cantidad, string $factor, string $resultado): void
    {
        $this->assertSame($resultado, (new ConversionPresentacionService)->cantidadBase($cantidad, $factor));
    }

    public function test_base_quantity_overflow_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new ConversionPresentacionService)->cantidadBase('9223372036854775808', '2');
    }

    #[TestWith(['100', '10', '10'])]
    #[TestWith(['10', '1', '10'])]
    #[TestWith(['1', '1', '1'])]
    #[TestWith(['18446744073709551615', '3', '6148914691236517205'])]
    public function test_destination_ratio_is_an_exact_integer(string $origen, string $destino, string $resultado): void
    {
        $this->assertSame($resultado, (new ConversionPresentacionService)->unidadesDestino($origen, $destino));
    }

    #[TestWith(['10', '3'])]
    #[TestWith(['1', '10'])]
    #[TestWith(['10', '0'])]
    public function test_incompatible_ratios_are_rejected(string $origen, string $destino): void
    {
        $this->expectException(ValidationException::class);
        (new ConversionPresentacionService)->unidadesDestino($origen, $destino);
    }

    public function test_a_box_and_a_base_can_both_have_factor_one(): void
    {
        $unidades = [$this->unidad(1, '1', null, true), $this->unidad(2, '1', 1)];
        $antes = array_map(static fn (UnidadComercial $unidad): array => $unidad->getAttributes(), $unidades);
        (new ConversionPresentacionService)->validarCadena($this->producto(), $unidades);
        $this->assertSame($antes, array_map(static fn (UnidadComercial $unidad): array => $unidad->getAttributes(), $unidades));
        $this->assertFalse($unidades[1]->es_unidad_base);
    }

    public function test_full_chains_and_a_new_inactive_presentation_are_supported(): void
    {
        $nueva = $this->unidad(null, '1000', 3);
        (new ConversionPresentacionService)->validarCadena($this->producto(), [
            $this->unidad(1, '1', null, true), $this->unidad(2, '10', 1), $this->unidad(3, '100', 2), $nueva,
        ]);
        $this->assertNull($nueva->getKey());
    }

    /** @return iterable<string, array{string}> */
    public static function cadenasInvalidas(): iterable
    {
        foreach (['sin base', 'dos bases', 'autorreferencia', 'ciclo', 'destino inexistente', 'otro producto', 'no divisible', 'base factor distinto', 'base con destino', 'no base sin destino', 'duplicada', 'factor decimal', 'bandera invalida'] as $caso) {
            yield $caso => [$caso];
        }
    }

    #[DataProvider('cadenasInvalidas')]
    public function test_invalid_chains_are_rejected(string $caso): void
    {
        $base = $this->unidad(1, '1', null, true);
        $extra = $this->unidad(2, '10', 1);
        $unidades = [$base, $extra];
        switch ($caso) {
            case 'sin base':
                $base->es_unidad_base = false;
                $base->id_unidad_fraccionamiento = 2;
                break;
            case 'dos bases':
                $extra->es_unidad_base = true;
                $extra->factor_conversion_base = '1';
                $extra->id_unidad_fraccionamiento = null;
                break;
            case 'autorreferencia':
                $extra->id_unidad_fraccionamiento = 2;
                break;
            case 'ciclo':
                $extra->id_unidad_fraccionamiento = 3;
                $unidades[] = $this->unidad(3, '10', 2);
                break;
            case 'destino inexistente':
                $extra->id_unidad_fraccionamiento = 999;
                break;
            case 'otro producto':
                $extra->id_producto = 99;
                break;
            case 'no divisible':
                $unidades[] = $this->unidad(3, '25', 2);
                break;
            case 'base factor distinto':
                $base->factor_conversion_base = '2';
                break;
            case 'base con destino':
                $base->id_unidad_fraccionamiento = 2;
                break;
            case 'no base sin destino':
                $extra->id_unidad_fraccionamiento = null;
                break;
            case 'duplicada':
                $unidades[] = clone $extra;
                break;
            case 'factor decimal':
                $extra->factor_conversion_base = '1.5';
                break;
            case 'bandera invalida':
                $extra->setRawAttributes(array_replace($extra->getAttributes(), ['es_unidad_base' => 2]));
                break;
        }
        $this->expectException(ValidationException::class);
        (new ConversionPresentacionService)->validarCadena($this->producto(), $unidades);
    }

    public function test_editing_a_destination_factor_checks_its_existing_containers_too(): void
    {
        $this->expectException(ValidationException::class);
        (new ConversionPresentacionService)->validarCadena($this->producto(), [
            $this->unidad(1, '1', null, true), $this->unidad(2, '30', 1), $this->unidad(3, '100', 2),
        ]);
    }

    public function test_an_active_product_requires_its_base_to_be_active(): void
    {
        $producto = $this->producto();
        $producto->estado = 'ACTIVO';
        $this->expectException(ValidationException::class);
        (new ConversionPresentacionService)->validarCadena($producto, [$this->unidad(1, '1', null, true)]);
    }

    public function test_an_inactive_product_can_keep_an_inactive_base_without_replacing_it(): void
    {
        $producto = $this->producto();
        $producto->estado = 'INACTIVO';
        $base = $this->unidad(1, '1', null, true);
        (new ConversionPresentacionService)->validarCadena($producto, [$base]);
        $this->assertSame(1, $base->getKey());
        $this->assertSame('INACTIVO', $base->estado);
    }

    private function producto(): Producto
    {
        return (new Producto)->newFromBuilder(['id_producto' => 7]);
    }

    private function unidad(?int $id, string $factor, ?int $destino, bool $base = false): UnidadComercial
    {
        return (new UnidadComercial)->newFromBuilder([
            'id_unidad_comercial' => $id, 'id_producto' => 7, 'factor_conversion_base' => $factor,
            'es_unidad_base' => $base, 'id_unidad_fraccionamiento' => $destino, 'estado' => 'INACTIVO',
        ]);
    }
}
