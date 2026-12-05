<?php

namespace Tests\Unit;

use App\Support\CanitoFase4Database;
use App\Support\CanitoFase5Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoFase5IsolationTest extends TestCase
{
    private const PIN = 'farmacia_recuperacion_20990101_020304';

    /** @return array<string, mixed> */
    private function profile(): array
    {
        return ['host' => '127.0.0.1', 'port' => 3317, 'database' => self::PIN, 'username' => 'root',
            'password' => 'NOT_A_REAL_PASSWORD', 'nonce' => str_repeat('b', 32), 'expected_pid' => 1499];
    }

    public static function rejectedTargets(): iterable
    {
        yield ['port', 3306];
        yield ['port', 3316];
        yield ['host', 'localhost'];
        yield ['database', 'farmacia'];
        yield ['database', CanitoFase4Database::SOURCE];
        yield ['database', CanitoFase4Database::PHASE4_COPY];
        yield ['read', ['port' => 3306]];
        yield ['write', ['database' => 'farmacia']];
        yield ['url', 'mysql://127.0.0.1:3306/farmacia'];
        yield ['username', 'canito_adecuacion'];
        yield ['expected_pid', 0];
        yield ['expected_pid', '1499'];
    }

    #[DataProvider('rejectedTargets')]
    public function test_invalid_scope_is_rejected_without_opening_pdo(string $key, mixed $value): void
    {
        $profile = $this->profile();
        $profile[$key] = $value;
        $this->expectException(RuntimeException::class);
        new CanitoFase5Database($profile);
    }

    public function test_both_preserved_databases_are_rejected_even_when_selected_as_pin(): void
    {
        foreach ([CanitoFase4Database::SOURCE, CanitoFase4Database::PHASE4_COPY] as $pin) {
            $profile = $this->profile();
            $profile['database'] = $pin;
            try {
                CanitoFase4Database::assertTarget($profile, $pin);
                $this->fail('Una copia preservada no puede ser destino.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }

    public static function forbiddenSql(): iterable
    {
        yield ['INSERT INTO existencia_presentacion (cantidad) VALUES (?)'];
        yield ['UPDATE existencia_presentacion SET cantidad=?'];
        yield ['INSERT INTO lote (codigo_lote) VALUES (?)'];
        yield ['UPDATE lote SET cantidad_disponible=?'];
        yield ['INSERT INTO movimiento_presentacion (tipo) VALUES (?)'];
        yield ['INSERT INTO detalle_movimiento_presentacion (cantidad) VALUES (?)'];
        yield ['INSERT INTO usuario (login) VALUES (?)'];
        yield ['UPDATE producto SET estado=?'];
        yield ['DELETE FROM unidad_comercial'];
        yield ['ALTER TABLE unidad_comercial ADD x INT'];
        yield ['CREATE TABLE otra (id INT)'];
        yield ['SET GLOBAL read_only=0'];
        yield ['SELECT * FROM farmacia.producto'];
        yield ['SELECT Priv FROM mysql.global_priv'];
        yield ['SELECT * FROM producto; DELETE FROM unidad_comercial'];
        yield ['SELECT SLEEP(1)'];
    }

    #[DataProvider('forbiddenSql')]
    public function test_inventory_accounts_schemas_and_global_settings_cannot_be_changed(string $sql): void
    {
        $tables = array_keys((require __DIR__.'/../../database/canito_schema.php')['tables']);
        $this->expectException(RuntimeException::class);
        CanitoFase5Database::assertPhase5ApplicationSql($sql, $tables);
    }

    public static function approvedSql(): iterable
    {
        yield ['select * from producto where id_producto = ? for update'];
        yield ['insert into producto (nombre) values (?)'];
        yield ['insert into unidad_comercial (id_producto,nombre) values (?,?)'];
        yield ['update unidad_comercial set nombre = ? where id_unidad_comercial = ?'];
        yield ['select * from existencia_presentacion where id_unidad_comercial = ?'];
        yield ['SELECT DATABASE() AS base, @@port AS puerto, @@server_id AS servidor'];
    }

    #[DataProvider('approvedSql')]
    public function test_only_the_scoped_catalogue_operations_are_accepted(string $sql): void
    {
        $tables = array_keys((require __DIR__.'/../../database/canito_schema.php')['tables']);
        CanitoFase5Database::assertPhase5ApplicationSql($sql, $tables);
        $this->assertTrue(true);
    }

    public function test_debug_output_does_not_expose_credentials_and_default_phase4_is_preserved(): void
    {
        $context = new CanitoFase5Database($this->profile());
        $this->assertStringNotContainsString('NOT_A_REAL_PASSWORD', json_encode($context->__debugInfo()));
        $phase4 = new CanitoFase4Database($this->profile());
        $source = new \ReflectionMethod(CanitoFase4Database::class, 'sourceDatabase');
        $this->assertSame(CanitoFase4Database::SOURCE, $source->invoke($phase4));
        $this->assertSame(CanitoFase4Database::PHASE4_COPY, (new \ReflectionMethod(CanitoFase5Database::class, 'sourceDatabase'))->invoke($context));
        $this->assertSame([], $context->queries);
    }
}
