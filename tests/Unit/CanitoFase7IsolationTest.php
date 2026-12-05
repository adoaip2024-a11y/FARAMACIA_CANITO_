<?php

namespace Tests\Unit;

use App\Support\CanitoFase4Database;
use App\Support\CanitoFase7Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoFase7IsolationTest extends TestCase
{
    public static function rejectedTargets(): iterable
    {
        foreach ([CanitoFase4Database::SOURCE, CanitoFase4Database::PHASE4_COPY, CanitoFase4Database::PHASE5_COPY, CanitoFase4Database::PHASE6_COPY, 'farmacia'] as $database) {
            yield [$database, 3317];
        }
        yield ['farmacia_recuperacion_20990101_030405', 3306];
        yield ['farmacia_recuperacion_20990101_030405', 3316];
    }

    #[DataProvider('rejectedTargets')]
    public function test_preserved_databases_and_other_ports_are_never_write_targets(string $database, int $port): void
    {
        $this->expectException(RuntimeException::class);
        new CanitoFase7Database(['host' => '127.0.0.1', 'port' => $port, 'database' => $database, 'username' => 'root',
            'password' => 'NOT_A_REAL_PASSWORD', 'nonce' => str_repeat('d', 32), 'expected_pid' => 1499]);
    }

    public static function rejectedSql(): iterable
    {
        foreach (['DELETE FROM compra', 'ALTER TABLE compra ADD x INT', 'UPDATE detalle_compra SET cantidad=1',
            'INSERT INTO usuario (login) VALUES (?)', 'UPDATE usuario SET password=?', 'SET GLOBAL read_only=0',
            'SELECT * FROM farmacia.compra', 'SELECT Priv FROM mysql.global_priv', 'CREATE USER x', 'SELECT * FROM compra; SELECT * FROM usuario'] as $sql) {
            yield [$sql];
        }
    }

    #[DataProvider('rejectedSql')]
    public function test_unsafe_sql_and_historical_quantity_updates_are_rejected(string $sql): void
    {
        $this->expectException(RuntimeException::class);
        CanitoFase7Database::assertPhase7ApplicationSql($sql, array_keys((require dirname(__DIR__, 2).'/database/canito_schema.php')['tables']));
    }

    #[TestWith(['INSERT INTO proveedor (nombre) VALUES (?)'])]
    #[TestWith(['INSERT INTO detalle_compra (cantidad) VALUES (?)'])]
    #[TestWith(['UPDATE compra SET estado=? WHERE id_compra=?'])]
    #[TestWith(['SELECT * FROM lote WHERE id_producto=? FOR UPDATE'])]
    public function test_only_scoped_purchase_and_inventory_queries_are_allowed(string $sql): void
    {
        CanitoFase7Database::assertPhase7ApplicationSql($sql, array_keys((require dirname(__DIR__, 2).'/database/canito_schema.php')['tables']));
        $this->assertTrue(true);
    }
}
