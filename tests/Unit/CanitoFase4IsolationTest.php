<?php

namespace Tests\Unit;

use App\Support\CanitoFase4Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoFase4IsolationTest extends TestCase
{
    private const PIN = 'farmacia_recuperacion_20990101_010203';

    private static function profile(): array
    {
        return ['host' => '127.0.0.1', 'port' => 3317, 'database' => self::PIN, 'username' => 'root'];
    }

    public static function invalidTargets(): iterable
    {
        yield 'produccion' => ['port', 3306];
        yield 'laboratorio' => ['port', 3316];
        yield 'socket local' => ['host', 'localhost'];
        yield 'otro servidor' => ['host', '127.0.0.2'];
        yield 'otra base' => ['database', 'farmacia'];
        yield 'origen protegido' => ['database', CanitoFase4Database::SOURCE];
        yield 'url alternativa' => ['url', 'mysql://127.0.0.1:3306/farmacia'];
        yield 'lectura alternativa' => ['read', ['host' => '127.0.0.1', 'port' => 3306]];
        yield 'escritura alternativa' => ['write', ['database' => 'farmacia']];
        yield 'named pipe' => ['unix_socket', 'mysql'];
        yield 'usuario diferente' => ['username', 'otro'];
    }

    #[DataProvider('invalidTargets')]
    public function test_other_destinations_are_rejected_before_opening_pdo(string $key, mixed $value): void
    {
        $profile = self::profile();
        $profile[$key] = $value;
        $this->expectException(RuntimeException::class);
        CanitoFase4Database::assertTarget($profile, self::PIN);
    }

    public function test_protected_copy_cannot_be_selected_even_as_the_pinned_database(): void
    {
        $profile = self::profile();
        $profile['database'] = CanitoFase4Database::SOURCE;
        $this->expectException(RuntimeException::class);
        CanitoFase4Database::assertTarget($profile, CanitoFase4Database::SOURCE);
    }

    public function test_only_exact_isolated_target_is_accepted_and_debug_output_contains_no_credential(): void
    {
        $profile = self::profile() + ['password' => 'NOT_A_REAL_PASSWORD', 'nonce' => str_repeat('a', 32)];
        $context = new CanitoFase4Database($profile);
        $this->assertSame(self::PIN, $context->database());
        $this->assertStringNotContainsString('NOT_A_REAL_PASSWORD', json_encode($context->__debugInfo()));
        $this->assertSame([], $context->queries);
    }

    public static function rejectedSql(): iterable
    {
        yield ['DELETE FROM producto'];
        yield ['DROP DATABASE farmacia'];
        yield ['ALTER TABLE producto ADD x INT'];
        yield ['CREATE TABLE producto (id INT)'];
        yield ['SET GLOBAL read_only=0'];
        yield ['USE farmacia'];
        yield ['SELECT * FROM '.chr(96).CanitoFase4Database::SOURCE.chr(96).'.producto'];
        yield ['SELECT * FROM farmacia.producto'];
        yield ['SELECT Priv FROM mysql.global_priv'];
        yield ['SELECT * FROM otra_tabla'];
        yield ['SELECT SLEEP(1)'];
        yield ['SELECT * FROM producto; SELECT * FROM usuario'];
        yield ['UPDATE producto SET nombre=? -- comentario'];
    }

    #[DataProvider('rejectedSql')]
    public function test_unsafe_sql_is_rejected_before_execution(string $sql): void
    {
        $this->expectException(RuntimeException::class);
        CanitoFase4Database::assertApplicationSql($sql, ['producto', 'unidad_comercial']);
    }

    public static function permittedSql(): iterable
    {
        yield ['select * from producto where id_producto = ?'];
        yield ['insert into unidad_comercial (id_producto,nombre) values (?,?)'];
        yield ['update producto set nombre = ? where id_producto = ?'];
        yield ['select * from producto where exists (select 1 from unidad_comercial where id_producto = ?) for update'];
    }

    #[DataProvider('permittedSql')]
    public function test_bound_catalog_queries_keep_the_same_database_scope(string $sql): void
    {
        CanitoFase4Database::assertApplicationSql($sql, ['producto', 'unidad_comercial']);
        $this->assertTrue(true);
    }
}
