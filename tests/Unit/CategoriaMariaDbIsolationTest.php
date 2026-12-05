<?php

namespace Tests\Unit;

use App\Support\CanitoCategoriaValidation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CategoriaMariaDbIsolationTest extends TestCase
{
    public static function invalidTargets(): iterable
    {
        yield ['port', 3306];
        yield ['port', 3316];
        yield ['host', 'localhost'];
        yield ['database', 'farmacia'];
        yield ['database', 'farmacia_recuperacion_20261127_003811'];
        yield ['username', 'canito_app_farmacia'];
        yield ['url', 'mysql://127.0.0.1:3306/farmacia'];
        yield ['read', ['port' => 3306]];
        yield ['write', ['port' => 3306]];
        yield ['expected_pid', null];
    }

    #[DataProvider('invalidTargets')]
    public function test_other_destinations_are_rejected_before_sql(string $key, mixed $value): void
    {
        $profile = ['host' => '127.0.0.1', 'port' => 3317, 'database' => 'farmacia_recuperacion_20990101_010203',
            'username' => 'root', 'password' => 'OFFLINE_ONLY', 'nonce' => str_repeat('a', 32), 'expected_pid' => 1234];
        $profile[$key] = $value;
        $this->expectException(RuntimeException::class);
        new CanitoCategoriaValidation($profile);
    }

    public static function unsafeSql(): iterable
    {
        yield ['UPDATE usuario SET password=?'];
        yield ['DELETE FROM categoria'];
        yield ['UPDATE lote SET cantidad_disponible=0'];
        yield ['SET GLOBAL read_only=0'];
        yield ['SELECT * FROM farmacia.categoria'];
        yield ['SELECT * FROM mysql.global_priv'];
        yield ['INSERT INTO migrations (migration) VALUES (?)'];
    }

    #[DataProvider('unsafeSql')]
    public function test_sql_outside_the_disposable_fixture_scope_is_rejected(string $sql): void
    {
        $this->expectException(RuntimeException::class);
        CanitoCategoriaValidation::assertCategorySql($sql, ['categoria', 'producto', 'usuario', 'migrations', 'lote']);
    }

    public function test_catalog_queries_and_updates_keep_the_existing_schema(): void
    {
        foreach (['select * from categoria where nombre like ?', 'insert into categoria (nombre) values (?)',
            'update categoria set estado=? where id_categoria=?'] as $sql) {
            CanitoCategoriaValidation::assertCategorySql($sql, ['categoria']);
        }
        $this->assertTrue(true);
    }
}
