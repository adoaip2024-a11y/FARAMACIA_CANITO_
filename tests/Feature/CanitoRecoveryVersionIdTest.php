<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

class CanitoRecoveryVersionIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2).'/database/canito_recovery_version_id.php';
    }

    private function accounts(string $root, string $system = '{"access":18446744073709551615,"account_locked":true}'): string
    {
        return json_encode([
            ['Host' => '127.0.0.1', 'User' => 'root', 'PrivHex' => bin2hex($root)],
            ['Host' => 'localhost', 'User' => 'mariadb.sys', 'PrivHex' => bin2hex($system)],
        ], JSON_THROW_ON_ERROR);
    }

    public function test_only_root_version_id_may_change_and_json_property_order_is_irrelevant(): void
    {
        $before = $this->accounts('{"access":549755813887,"plugin":"mysql_native_password","authentication_string":"SYNTHETIC","account_locked":false}');
        $after = $this->accounts('{"account_locked":false,"version_id":101116,"authentication_string":"SYNTHETIC","plugin":"mysql_native_password","access":549755813887}');
        $result = canitoCompareVersionId($before, $after);
        $this->assertTrue($result['only_root_version_id_changed']);
        $this->assertSame(101116, $result['version_id']);
        $this->assertSame(2, $result['accounts']);
    }

    #[TestWith(['password'])]
    #[TestWith(['access'])]
    #[TestWith(['plugin'])]
    #[TestWith(['locked'])]
    #[TestWith(['other_account'])]
    #[TestWith(['bigint_digit'])]
    #[TestWith(['bigint_type'])]
    #[TestWith(['version_type'])]
    #[TestWith(['version_wrong'])]
    #[TestWith(['missing_property'])]
    public function test_other_changes_and_integer_precision_loss_are_rejected(string $change): void
    {
        $root = ['access' => 549755813887, 'plugin' => 'mysql_native_password', 'authentication_string' => 'SYNTHETIC', 'account_locked' => false];
        $before = $this->accounts(json_encode($root, JSON_THROW_ON_ERROR));
        $root['version_id'] = 101116;
        $system = '{"access":18446744073709551615,"account_locked":true}';
        switch ($change) {
            case 'password': $root['authentication_string'] = 'DIFFERENT';
                break;
            case 'access': $root['access'] = 0;
                break;
            case 'plugin': $root['plugin'] = 'OTHER';
                break;
            case 'locked': $root['account_locked'] = true;
                break;
            case 'other_account': $system = '{"access":18446744073709551615,"account_locked":false}';
                break;
            case 'bigint_digit': $system = '{"access":18446744073709551614,"account_locked":true}';
                break;
            case 'bigint_type': $system = '{"access":"18446744073709551615","account_locked":true}';
                break;
            case 'version_type': $root['version_id'] = '101116';
                break;
            case 'version_wrong': $root['version_id'] = 100509;
                break;
            case 'missing_property': unset($root['plugin']);
                break;
        }
        $this->expectException(RuntimeException::class);
        canitoCompareVersionId($before, $this->accounts(json_encode($root, JSON_THROW_ON_ERROR), $system));
    }

    public function test_corrected_bootstrap_and_offline_update_are_pinned_without_running_sql(): void
    {
        $directory = str_replace("'", "''", dirname(__DIR__, 2).'/database');
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
$tokens=$null;$errors=$null
$null=[Management.Automation.Language.Parser]::ParseFile('__DIR__/canito_recovery_repair_version_id.ps1',[ref]$tokens,[ref]$errors)
if($errors.Count){throw 'AST no válido'}
. '__DIR__/canito_recovery_repair_version_id.ps1' -LibraryOnly
if(-not $RepairLibraryOnly){throw 'El modo biblioteca de reparación no se conservó'}
$repairSource=[IO.File]::ReadAllText('__DIR__/canito_recovery_repair_version_id.ps1')
if(-not $repairSource.Contains('if (-not $RepairLibraryOnly) { Invoke-RecoveryVersionIdRepair }')){throw 'La carga del módulo puede omitir la reparación solicitada'}
$sql=Get-RecoveryCredentialSql ('x'*64)
if($sql -notmatch '"version_id":101116'){throw 'Falta version_id en bootstrap'}
$update=Get-RecoveryVersionIdUpdateSql
if($update -cne "UPDATE mysql.global_priv SET Priv=JSON_SET(Priv,'$.version_id',101116) WHERE BINARY User=BINARY 'root' AND BINARY Host=BINARY '127.0.0.1' AND COALESCE(JSON_VALUE(Priv,'$.version_id'),0)=0 LIMIT 1;"){throw 'UPDATE fuera del alcance autorizado'}
if($update -match 'GRANT|REVOKE|authentication_string|password|SET access|SET plugin'){throw 'Otra propiedad en UPDATE'}
$arguments=@(Get-RecoveryVersionIdBootstrapArguments)
if($arguments.Count -ne 6 -or $arguments[0] -cne '--defaults-file=D:\canito_mariadb_recuperacion\canito-recovery.ini' -or $arguments[1] -cne '--bootstrap' -or $arguments[2] -cne '--skip-networking' -or $arguments[3] -cne '--skip-log-bin' -or $arguments[4] -cne '--innodb-stats-auto-recalc=0' -or $arguments[5] -cne '--console'){throw 'Argumentos de aislamiento no válidos'}
'VERSION_REPAIR_SCOPE_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__DIR__', $directory, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('VERSION_REPAIR_SCOPE_OK', $process->getOutput());
    }
}
