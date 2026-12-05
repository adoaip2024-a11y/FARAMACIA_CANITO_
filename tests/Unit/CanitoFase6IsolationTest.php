<?php

namespace Tests\Unit;

use App\Support\CanitoFase4Database;
use App\Support\CanitoFase6Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoFase6IsolationTest extends TestCase
{
    public static function rejectedSql(): iterable
    {
        foreach (['DELETE FROM lote', 'SET GLOBAL read_only=0', 'CREATE TABLE lote (id INT)',
            'UPDATE usuario SET estado=?', 'INSERT INTO compra (fecha) VALUES (?)', 'UPDATE producto SET nombre=?',
            'SELECT * FROM farmacia.lote', 'SELECT Priv FROM mysql.global_priv', 'SELECT * FROM lote; SELECT * FROM usuario',
            'SELECT * FROM '.CanitoFase4Database::PHASE5_COPY.'.lote'] as $sql) {
            yield [$sql];
        }
    }

    #[DataProvider('rejectedSql')]
    public function test_rejects_sql_outside_disposable_inventory_scope(string $sql): void
    {
        $this->expectException(RuntimeException::class);
        CanitoFase6Database::assertPhase6ApplicationSql($sql, $this->tables());
    }

    public static function allowedSql(): iterable
    {
        yield ['SELECT * FROM lote WHERE id_producto=? FOR UPDATE'];
        yield ['INSERT INTO existencia_presentacion (id_lote,cantidad) VALUES (?,?)'];
        yield ['UPDATE lote SET cantidad_disponible=? WHERE id_lote=?'];
        yield ['INSERT INTO detalle_movimiento_presentacion (cantidad) VALUES (?)'];
    }

    #[DataProvider('allowedSql')]
    public function test_accepts_inventory_sql_with_bound_values(string $sql): void
    {
        CanitoFase6Database::assertPhase6ApplicationSql($sql, $this->tables());
        $this->assertTrue(true);
    }

    public static function protectedTargets(): iterable
    {
        foreach ([CanitoFase4Database::SOURCE, CanitoFase4Database::PHASE4_COPY, CanitoFase4Database::PHASE5_COPY, 'farmacia'] as $database) {
            yield [$database, 3317];
        }
        yield ['farmacia_recuperacion_20990101_020304', 3306];
        yield ['farmacia_recuperacion_20990101_020304', 3316];
    }

    #[DataProvider('protectedTargets')]
    public function test_rejects_preserved_databases_and_other_ports_before_pdo(string $database, int $port): void
    {
        $this->expectException(RuntimeException::class);
        new CanitoFase6Database(['host' => '127.0.0.1', 'port' => $port, 'database' => $database, 'username' => 'root',
            'password' => 'NOT_A_REAL_PASSWORD', 'nonce' => str_repeat('c', 32), 'expected_pid' => 1499]);
    }

    private function tables(): array
    {
        return array_keys((require dirname(__DIR__, 2).'/database/canito_schema.php')['tables']);
    }
}
