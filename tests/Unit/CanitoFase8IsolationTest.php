<?php

namespace Tests\Unit;

use App\Support\CanitoFase4Database;
use App\Support\CanitoFase8Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoFase8IsolationTest extends TestCase
{
    public static function protectedTargets(): iterable
    {
        foreach ([CanitoFase4Database::SOURCE, CanitoFase4Database::PHASE4_COPY, CanitoFase4Database::PHASE5_COPY, CanitoFase4Database::PHASE6_COPY, CanitoFase4Database::PHASE7_COPY, 'farmacia'] as $db) {
            yield [$db, 3317];
        }
        yield ['farmacia_recuperacion_20990101_010203', 3306];
        yield ['farmacia_recuperacion_20990101_010203', 3316];
    }

    #[DataProvider('protectedTargets')]
    public function test_other_ports_and_all_five_preserved_copies_are_rejected_before_pdo(string $database, int $port): void
    {
        $this->expectException(RuntimeException::class);
        new CanitoFase8Database(['host' => '127.0.0.1', 'port' => $port, 'database' => $database, 'username' => 'root', 'password' => 'NOT_A_REAL_PASSWORD', 'nonce' => str_repeat('e', 32), 'expected_pid' => 1499]);
    }

    #[TestWith(['DELETE FROM venta'])]
    #[TestWith(['UPDATE detalle_venta SET cantidad=1'])]
    #[TestWith(['UPDATE detalle_pago SET monto=1'])]
    #[TestWith(['UPDATE usuario SET password=?'])]
    #[TestWith(['CREATE TABLE cliente (id INT)'])]
    #[TestWith(['SET GLOBAL read_only=0'])]
    #[TestWith(['SELECT * FROM farmacia.venta'])]
    #[TestWith(['SELECT Priv FROM mysql.global_priv'])]
    public function test_sql_outside_new_sale_scope_is_rejected(string $sql): void
    {
        $this->expectException(RuntimeException::class);
        CanitoFase8Database::assertPhase8ApplicationSql($sql, $this->tables());
    }

    #[TestWith(['INSERT INTO cliente (nombre) VALUES (?)'])]
    #[TestWith(['INSERT INTO detalle_venta_lote (cantidad) VALUES (?)'])]
    #[TestWith(['UPDATE existencia_presentacion SET cantidad=? WHERE id_existencia_presentacion=?'])]
    public function test_scoped_sales_queries_are_accepted(string $sql): void
    {
        CanitoFase8Database::assertPhase8ApplicationSql($sql, $this->tables());
        $this->assertTrue(true);
    }

    private function tables(): array
    {
        return array_keys((require dirname(__DIR__, 2).'/database/canito_schema.php')['tables']);
    }
}
