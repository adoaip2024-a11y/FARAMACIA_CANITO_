<?php

namespace Tests\Unit;

use App\Support\CanitoProduction;
use App\Support\CanitoProductionApplicationProfile;
use App\Support\CanitoProductionObserver;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanitoProductionPolicyTest extends TestCase
{
    public function test_configuration_is_pinned_to_one_production_schema(): void
    {
        $connection = CanitoProduction::connection('offline-test');
        CanitoProduction::assertConfiguration([CanitoProduction::CONNECTION => $connection], CanitoProduction::CONNECTION);
        $this->assertSame('farmacia', $connection['database']);
        $this->assertSame(3306, $connection['port']);
        $this->assertFalse($connection['options'][\PDO::MYSQL_ATTR_LOCAL_INFILE]);
    }

    #[TestWith(['port', 3316])]
    #[TestWith(['database', 'otra_base'])]
    #[TestWith(['username', 'root'])]
    #[TestWith(['url', 'mysql://root@localhost/farmacia'])]
    #[TestWith(['read', ['host' => 'localhost']])]
    #[TestWith(['write', null])]
    #[TestWith(['options', [1002 => 'USE otra_base']])]
    public function test_connection_escape_routes_are_rejected(string $key, mixed $value): void
    {
        $connection = CanitoProduction::connection('offline-test');
        $connection[$key] = $value;
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertConfiguration([CanitoProduction::CONNECTION => $connection], CanitoProduction::CONNECTION);
    }

    public function test_any_second_connection_is_rejected(): void
    {
        $connection = CanitoProduction::connection('offline-test');
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertConfiguration([CanitoProduction::CONNECTION => $connection, 'extra' => $connection], CanitoProduction::CONNECTION);
    }

    #[TestWith(['farmacia', true])]
    #[TestWith(['farma%', true])]
    #[TestWith(['farmac_a', true])]
    #[TestWith(['farmac\\_a', false])]
    #[TestWith(['otra_base', false])]
    public function test_privilege_scope_follows_sql_wildcards(string $pattern, bool $expected): void
    {
        $this->assertSame($expected, CanitoProductionObserver::schemaMatches($pattern));
    }

    public function test_application_overlay_has_no_root_or_other_connection(): void
    {
        $profile = CanitoProductionApplicationProfile::connection(['username' => 'canito_app_farmacia', 'password' => 'offline']);
        $this->assertSame('farmacia', $profile['database']);
        $this->assertSame(3306, $profile['port']);
        $this->expectException(RuntimeException::class);
        CanitoProductionApplicationProfile::connection(['username' => 'root', 'password' => 'offline']);
    }

    public function test_windows_identity_paths_use_equivalent_separators(): void
    {
        $this->assertSame('d:/xampp/mysql/data', CanitoProduction::path('D:\\XAMPP\\mysql\\data\\'));
    }

    public function test_evidence_hash_is_checked_before_json_is_trusted(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'canito-production-test-');
        file_put_contents($file, '{"synthetic":true}');
        try {
            $this->assertSame(['synthetic' => true], CanitoProduction::checkedJson($file, hash_file('sha256', $file)));
            $this->expectException(RuntimeException::class);
            CanitoProduction::checkedJson($file, str_repeat('0', 64));
        } finally {
            unlink($file);
        }
    }
}
