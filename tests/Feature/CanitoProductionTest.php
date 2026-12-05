<?php

namespace Tests\Feature;

use App\Support\CanitoProduction;
use App\Support\CanitoProductionObserver;
use App\Support\CanitoSchemaAdequacy;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MariaDbGrammar;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CanitoProductionTest extends TestCase
{
    public function test_powershell_timestamps_round_trip_through_the_unchanged_php_validator(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
[Globalization.CultureInfo]::CurrentCulture=[Globalization.CultureInfo]::GetCultureInfo('fr-FR')
$values=@('2026-11-16T18:03:51.4962208-04:00','2024-02-29T00:00:00Z','2026-11-16T12:34:56.1234567+05:45','2026-11-16T12:34:56.9999999+14:00')
$output=@(foreach($value in $values){Get-CanitoProductionTimestamp ([DateTimeOffset]::Parse($value,[Globalization.CultureInfo]::InvariantCulture))})
$output|ConvertTo-Json -Compress
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $timestamps = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-11-16T18:03:51.496220-04:00', $timestamps[0]);
        $this->assertSame('2024-02-29T00:00:00.000000+00:00', $timestamps[1]);
        foreach ($timestamps as $timestamp) {
            $this->assertMatchesRegularExpression('/\.\d{6}[+-]\d{2}:\d{2}$/D', $timestamp);
            $this->assertSame($timestamp, CanitoSchemaAdequacy::parseBackupTimestamp($timestamp)->format('Y-m-d\TH:i:s.uP'));
        }
    }

    public function test_real_evidence_and_operation_generators_emit_php_compatible_dates_offline(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
$script:Recorded=@{}
function Assert-CanitoProductionHost {[pscustomobject]@{pid=777;executable='D:\xampp\mysql\bin\mysqld.exe'}}
function Assert-CanitoPrivateDirectory {param($Path)}
function Assert-CanitoPrivateFile {param($Path)}
function Get-Process {throw 'No se permite consultar procesos reales en esta prueba'}
function Get-NetTCPConnection {throw 'No se permite consultar conexiones reales en esta prueba'}
function Invoke-WebRequest {param($Uri,[switch]$SkipHttpErrorCheck,$MaximumRedirection);[pscustomobject]@{StatusCode=503;Headers=@{'X-Canito-Maintenance'='farmacia'}}}
function Get-ChildItem {param($LiteralPath,$Filter);1..12|ForEach-Object {[pscustomobject]@{Name=('{0:00}.php' -f $_);BaseName=('{0:00}' -f $_)}}}
function Get-FileHash {param($LiteralPath,$Algorithm);[pscustomobject]@{Hash=if($LiteralPath -eq 'offline-backup'){'a'*64}elseif($LiteralPath -eq 'offline-snapshot'){'b'*64}else{'c'*64}}}
function Get-Content {
 param($LiteralPath,[switch]$Raw)
 switch($LiteralPath){
  'offline-inventory'{'{"writers_stopped":true,"recovery_access_verified":true,"profile_activated":true,"stopped_processes":[],"http_ports_must_be_closed":[]}'}
  'offline-restore'{@{status='OK';source_snapshot_sha256=('b'*64);backup_sha256=('a'*64);restored_port=3317;all_columns_equal=$true;all_structure_equal=$true;check_table_ok=$true;restored_database='farmacia_recuperacion_20261116_180000'}|ConvertTo-Json}
  'offline-preflight'{'{"status":"READ_ONLY_CHECK_OK","protected_rows_sha256":{"empleado":"synthetic","rol":"synthetic","usuario":"synthetic"}}'}
  default{throw 'Lectura de un archivo real no autorizada en la prueba'}
 }
}
function Write-CanitoNewFile {param($Path,$Content);$script:Recorded[$Path]=$Content}
New-CanitoProductionProof -Stage 1 -WriterInventory 'offline-inventory' -ProtectedManifest 'offline-protected' -OutputFile 'offline-proof'
Complete-CanitoProductionBackupEvidence -Backup 'offline-backup' -ExpectedSHA256 ('a'*64) -Snapshot 'offline-snapshot' -RestoreReport 'offline-restore' -PreflightReport 'offline-preflight' -Operator 'OFFLINE' -OutputFile 'offline-evidence'
$proof=$script:Recorded['offline-proof']|ConvertFrom-Json
$evidence=$script:Recorded['offline-evidence']|ConvertFrom-Json
@{checked_at=$proof.checked_at;verified_at=$evidence.verified_at}|ConvertTo-Json -Compress
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $timestamps = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        foreach (['checked_at', 'verified_at'] as $field) {
            $this->assertMatchesRegularExpression('/\.\d{6}[+-]\d{2}:\d{2}$/D', $timestamps[$field]);
            $this->assertInstanceOf(\DateTimeImmutable::class, CanitoSchemaAdequacy::parseBackupTimestamp($timestamps[$field]));
        }
    }

    public function test_real_approved_profile_hook_is_accepted_without_a_direct_bootstrap_call(): void
    {
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $hook = file_get_contents(database_path('canito_production_bootstrap_hook.php'));
        $this->assertStringNotContainsString('CanitoProductionApplicationProfile::install', $bootstrap);
        CanitoProduction::assertApprovedProfileHookSources($bootstrap, $hook);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['missing_invocation'])]
    #[TestWith(['alternative_hook'])]
    #[TestWith(['bootstrap_comment_only'])]
    #[TestWith(['wrong_profile_class'])]
    #[TestWith(['wrong_bootstrap_event'])]
    #[TestWith(['hook_comment_only'])]
    public function test_profile_hook_validation_rejects_modified_or_inactive_mechanisms(string $change): void
    {
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $hook = file_get_contents(database_path('canito_production_bootstrap_hook.php'));
        switch ($change) {
            case 'missing_invocation':
                $bootstrap = str_replace('$configureCanitoConnection($app);', '// Invocation removed.', $bootstrap);
                break;
            case 'alternative_hook':
                $bootstrap = str_replace('canito_production_bootstrap_hook.php', 'other_profile.php', $bootstrap);
                break;
            case 'bootstrap_comment_only':
                $bootstrap = '<?php /* CanitoProductionApplicationProfile::install */';
                break;
            case 'wrong_profile_class':
                $hook = str_replace('CanitoProductionApplicationProfile::install', 'OtherProfile::install', $hook);
                break;
            case 'wrong_bootstrap_event':
                $hook = str_replace('beforeBootstrapping', 'afterBootstrapping', $hook);
                break;
            case 'hook_comment_only':
                $hook = '<?php /* CanitoProductionApplicationProfile::install */';
                break;
        }
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertApprovedProfileHookSources($bootstrap, $hook);
    }

    #[TestWith(['application'])]
    #[TestWith(['production'])]
    public function test_real_hook_installs_application_profile_and_preserves_production_executor(string $mode): void
    {
        $script = <<<'PHP'
namespace App\Support {
    function is_file(string $path): bool
    {
        return $path === CanitoProductionApplicationProfile::FILE || \is_file($path);
    }
    function file_get_contents(string $path): string|false
    {
        return $path === CanitoProductionApplicationProfile::FILE
            ? '{"username":"canito_app_farmacia","password":"offline-fixture-only"}'
            : \file_get_contents($path);
    }
}
namespace {
    require 'vendor/autoload.php';
    $mode = $argv[1];
    putenv($mode === 'production' ? 'CANITO_EXECUTION_MODE=PRODUCTION' : 'CANITO_EXECUTION_MODE');
    $app = require 'bootstrap/app.php';
    $original = ['database' => ['default' => 'canito_production', 'connections' => ['canito_production' => ['username' => 'canito_adecuacion']]]];
    $app->instance('config', new \Illuminate\Config\Repository($original));
    $app['events']->dispatch('bootstrapping: '.\Illuminate\Foundation\Bootstrap\RegisterProviders::class, [$app]);
    $configuration = $app->make('config')->get('database');
    if ($mode === 'production') {
        if ($configuration !== $original['database']) {
            throw new \RuntimeException('El hook sustituyó la conexión del ejecutor.');
        }
    } else {
        if ($configuration['default'] !== 'canito_application' || array_keys($configuration['connections']) !== ['canito_application']
            || $configuration['connections']['canito_application']['username'] !== 'canito_app_farmacia'
            || $configuration['connections']['canito_application']['host'] !== '127.0.0.1'
            || $configuration['connections']['canito_application']['port'] !== 3306) {
            throw new \RuntimeException('El hook no instaló exclusivamente el perfil aprobado.');
        }
    }
    if ($app->resolved('db')) {
        throw new \RuntimeException('La prueba resolvió conexiones de base de datos.');
    }
    echo 'OFFLINE_REAL_HOOK_OK';
}
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, '--', $mode], base_path());
        $process->mustRun();
        $this->assertSame('OFFLINE_REAL_HOOK_OK', $process->getOutput());
    }

    public function test_phpmyadmin_page_timeout_remains_diagnostic_when_direct_http_checks_pass(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
$hash=(Get-FileHash -LiteralPath 'D:\xampp\phpMyAdmin\favicon.ico' -Algorithm SHA256).Hash.ToLowerInvariant()
$probe={param($Target,$Seconds)
 switch($Target){
  'ApachePhp'{[pscustomobject]@{Outcome='RESPONSE';StatusCode=302;Location='http://127.0.0.1/dashboard/';BodySHA256=$null}}
  'PhpMyAdminStatic'{[pscustomobject]@{Outcome='RESPONSE';StatusCode=200;Location='';BodySHA256=$hash}}
  'PhpMyAdminPage'{[pscustomobject]@{Outcome='TIMEOUT';StatusCode=$null;Location=$null;BodySHA256=$null}}
 }
}.GetNewClosure()
$report=Get-CanitoProductionHttpAvailability -IncludePhpMyAdminPage -Probe $probe
if(!$report.CriticalHttpChecksPassed -or $report.Status -cne 'HTTP_SERVICES_AVAILABLE' -or $report.DiagnosticWarnings -cnotcontains 'PHPMYADMIN_FULL_PAGE_DIAGNOSTIC_INCONCLUSIVE'){throw 'Se convierte una demora de interfaz en una caída sin pruebas directas'}
if(!$report.SQLIdentityAndSelectCheckRequired -or !$report.WriterIsolationChecksRequired){throw 'Se omitió el control SQL o el aislamiento de escritores'}
'OFFLINE_PMA_TIMEOUT_DIAGNOSTIC_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_PMA_TIMEOUT_DIAGNOSTIC_OK', $process->getOutput());
    }

    public function test_direct_http_failures_and_unexpected_redirects_still_prevent_verification(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
$hash=(Get-FileHash -LiteralPath 'D:\xampp\phpMyAdmin\favicon.ico' -Algorithm SHA256).Hash.ToLowerInvariant()
foreach($scenario in @('php_timeout','php_source_served','wrong_redirect','static_503','static_timeout','wrong_asset')){
 $probe={param($Target,$Seconds)
  if($Target -eq 'PhpMyAdminPage'){throw 'Se cargó la página completa sin solicitarla'}
  if($Target -eq 'ApachePhp'){
   $row=[pscustomobject]@{Outcome='RESPONSE';StatusCode=302;Location='http://127.0.0.1/dashboard/';BodySHA256=$null}
   switch($scenario){'php_timeout'{$row.Outcome='TIMEOUT'} 'php_source_served'{$row.StatusCode=200} 'wrong_redirect'{$row.Location='http://otro-servidor/dashboard/'}}
  }else{
   $row=[pscustomobject]@{Outcome='RESPONSE';StatusCode=200;Location='';BodySHA256=$hash}
   switch($scenario){'static_503'{$row.StatusCode=503} 'static_timeout'{$row.Outcome='TIMEOUT'} 'wrong_asset'{$row.BodySHA256='0'*64}}
  }
  $row
 }.GetNewClosure()
 $report=Get-CanitoProductionHttpAvailability -Probe $probe
 if($report.CriticalHttpChecksPassed -or $report.Status -cne 'HTTP_SERVICES_NOT_VERIFIED'){throw 'Se aceptó un fallo real del control HTTP directo'}
}
'OFFLINE_DIRECT_HTTP_FAILURES_REJECTED'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_DIRECT_HTTP_FAILURES_REJECTED', $process->getOutput());
    }

    public function test_scheduled_task_inventory_handles_exec_com_and_unknown_actions_under_strict_mode(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
function New-OfflineAction {param([string]$Type,[hashtable]$Fields);$row=[pscustomobject]$Fields;$row|Add-Member -NotePropertyName CimClass -NotePropertyValue ([pscustomobject]@{CimClassName=$Type});$row}
$task=[pscustomobject]@{TaskName='Offline';TaskPath='\Microsoft\Windows\Offline\';State='Ready'}
$exec=ConvertTo-CanitoTaskActionRecord $task (New-OfflineAction 'MSFT_TaskExecAction' @{Execute='C:\Windows\System32\defrag.exe';Arguments='-c';WorkingDirectory='C:\Windows'})
if($exec.Execute -cne 'C:\Windows\System32\defrag.exe' -or $exec.Arguments -cne '-c' -or $exec.WorkingDirectory -cne 'C:\Windows' -or $null -ne $exec.ClassId){throw 'Campos de Exec incorrectos'}
$missing=ConvertTo-CanitoTaskActionRecord $task (New-OfflineAction 'MSFT_TaskExecAction' @{Execute='native.exe'})
if($missing.Arguments -cne '' -or $missing.WorkingDirectory -cne ''){throw 'No tolera campos opcionales ausentes'}
$com=New-OfflineAction 'MSFT_TaskComHandlerAction' @{ClassId='{00000000-0000-0000-0000-000000000001}';Data='component-data'}
$com|Add-Member -MemberType ScriptProperty -Name Execute -Value {throw 'Se intentó leer Execute en una acción COM'}
$row=ConvertTo-CanitoTaskActionRecord $task $com
if($row.ClassId -cne '{00000000-0000-0000-0000-000000000001}' -or $row.Data -cne 'component-data' -or $null -ne $row.Execute){throw 'Campos COM incorrectos'}
$unknown=New-OfflineAction 'MSFT_TaskSendEmailAction' @{Server='synthetic'}
$unknown|Add-Member -MemberType ScriptProperty -Name Execute -Value {throw 'Se intentó leer Execute en un tipo desconocido'}
$row=Complete-CanitoTaskActionReview (ConvertTo-CanitoTaskActionRecord $task $unknown)
if($row.ReviewReasons -cnotcontains 'UNKNOWN_ACTION_TYPE' -or $row.OtherProperties -cnotcontains 'Server'){throw 'Se ignoró el tipo desconocido'}
'OFFLINE_TASK_TYPES_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_TASK_TYPES_OK', $process->getOutput());
    }

    public function test_scheduled_task_inventory_retains_unresolved_com_and_possible_writers(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
function Get-ScheduledTask {
 @(
 [pscustomobject]@{TaskName='Native';TaskPath='\Microsoft\Windows\Offline\';State='Ready';Actions=@([pscustomobject]@{CimClass=[pscustomobject]@{CimClassName='MSFT_TaskExecAction'};Execute='native.exe';Arguments='';WorkingDirectory=''})}
 [pscustomobject]@{TaskName='Unresolved';TaskPath='\Microsoft\Windows\Offline\';State='Ready';Actions=@([pscustomobject]@{CimClass=[pscustomobject]@{CimClassName='MSFT_TaskComHandlerAction'};ClassId='{00000000-0000-0000-0000-000000000001}';Data=''})}
 [pscustomobject]@{TaskName='Writer';TaskPath='\Offline\';State='Disabled';Actions=@([pscustomobject]@{CimClass=[pscustomobject]@{CimClassName='MSFT_TaskExecAction'};Execute='php.exe';Arguments='artisan schedule:run';WorkingDirectory='D:\xampp\htdocs\farmacia'})}
 [pscustomobject]@{TaskName='ComWriter';TaskPath='\Offline\';State='Ready';Actions=@([pscustomobject]@{CimClass=[pscustomobject]@{CimClassName='MSFT_TaskComHandlerAction'};ClassId='{00000000-0000-0000-0000-000000000002}';Data='D:\xampp\htdocs\farmacia'})}
 [pscustomobject]@{TaskName='Dispatcher';TaskPath='\Offline\';State='Ready';Actions=@([pscustomobject]@{CimClass=[pscustomobject]@{CimClassName='MSFT_TaskExecAction'};Execute='"C:\Windows\System32\rundll32.exe"';Arguments='unknown.dll,entry';WorkingDirectory=''})}
 [pscustomobject]@{TaskName='Unknown';TaskPath='\Offline\';State='Ready';Actions=@([pscustomobject]@{CimClass=[pscustomobject]@{CimClassName='FutureAction'};Opaque='synthetic'})}
 )
}
function Resolve-CanitoScheduledComAction {param($ClassId);if($ClassId -eq '{00000000-0000-0000-0000-000000000002}'){[pscustomobject]@{Hive='LocalMachine';View='Registry64';Kind='LocalService';Command='native.exe';AppId='synthetic';Service='Synthetic';ServiceDll='native.dll'}}}
function Get-CanitoTaskComponentEvidence {param($Command);[pscustomobject]@{Command=$Command;Path=$Command;Status='Valid';MicrosoftSigned=$true}}
$result=Get-CanitoScheduledTaskInventory
if($result.Status -cne 'BLOCKED_REQUIRES_REVIEW' -or $result.Actions.Count -ne 6 -or $result.RequiresReview.Count -ne 5){throw 'No conserva todas las acciones o permite continuar sin revisión'}
foreach($pair in @(@('Unresolved','COM_COMPONENT_UNRESOLVED'),@('Writer','POSSIBLE_FARMACIA_WRITER'),@('ComWriter','POSSIBLE_FARMACIA_WRITER'),@('Dispatcher','SCRIPT_OR_DISPATCHER_REQUIRES_REVIEW'),@('Unknown','UNKNOWN_ACTION_TYPE'))){
 $row=@($result.RequiresReview|Where-Object TaskName -CEQ $pair[0])
 if($row.Count -ne 1 -or $row[0].ReviewReasons -cnotcontains $pair[1]){throw 'Se perdió un bloqueo obligatorio'}
}
'OFFLINE_TASK_BLOCKING_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_TASK_BLOCKING_OK', $process->getOutput());
    }

    public function test_maintenance_preflight_loads_real_bootstrap_before_history_without_database_access(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $source = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', ". '$file'; Get-CanitoMaintenancePreflightPhp"]);
        $source->mustRun();
        $process = new Process([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', $source->getOutput(), '--', '--offline-context-check']);
        $process->mustRun();
        $report = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('OFFLINE_BOOTSTRAP_CONTEXT_OK', $report['status']);
        $this->assertSame(Application::class, $report['application']);
        $this->assertSame(29, $report['history']);
        $this->assertFalse($report['database_resolved']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
            DB::extend($name, static fn (array $config, string $name): MySqlConnection => new MySqlConnection(
                static fn () => throw new LogicException('Conexión real prohibida en pruebas de producción.'),
                'offline', '', ['driver' => 'mysql', 'name' => $name],
            ));
        }
    }

    private function report(): array
    {
        $accounts = [];
        foreach ([['root', 'localhost'], ['canito_adecuacion', '127.0.0.1'], ['canito_app_farmacia', '127.0.0.1'], ['otra_app', '127.0.0.1']] as [$user, $host]) {
            $accounts[] = ['User' => $user, 'Host' => $host, 'grantee' => "'{$user}'@'{$host}'", 'locked' => 'false', 'is_role' => 'N', 'max_user_connections' => $user === 'canito_adecuacion' ? 1 : 0];
        }
        $global = [];
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER'] as $privilege) {
            $global[] = ['GRANTEE' => $accounts[0]['grantee'], 'PRIVILEGE_TYPE' => $privilege, 'IS_GRANTABLE' => 'YES'];
        }
        $grants = [];
        foreach (['ALTER', 'CREATE', 'DROP', 'INSERT', 'SELECT', 'UPDATE'] as $privilege) {
            $grants[] = ['GRANTEE' => $accounts[1]['grantee'], 'TABLE_SCHEMA' => 'farmacia', 'PRIVILEGE_TYPE' => $privilege, 'IS_GRANTABLE' => 'NO'];
        }
        $grants[] = ['GRANTEE' => $accounts[2]['grantee'], 'TABLE_SCHEMA' => 'farmacia', 'PRIVILEGE_TYPE' => 'SELECT', 'IS_GRANTABLE' => 'NO'];
        $grants[] = ['GRANTEE' => $accounts[3]['grantee'], 'TABLE_SCHEMA' => 'otra_base', 'PRIVILEGE_TYPE' => 'UPDATE', 'IS_GRANTABLE' => 'NO'];

        return ['identity' => ['db' => 'farmacia', 'port' => 3306, 'server_id' => 1, 'version' => '10.11.16-MariaDB', 'datadir' => 'D:\\xampp\\mysql\\data\\', 'basedir' => 'D:/xampp/mysql/', 'account' => 'root@localhost', 'read_only' => 0],
            'observer_id' => 10, 'accounts' => $accounts, 'global_grants' => $global, 'schema_grants' => $grants,
            'security_flags' => [['VARIABLE_NAME' => 'SKIP_GRANT_TABLES', 'VARIABLE_VALUE' => 'OFF'], ['VARIABLE_NAME' => 'EVENT_SCHEDULER', 'VARIABLE_VALUE' => 'OFF']], 'replication_channels' => [],
            'table_grants' => [], 'column_grants' => [], 'routine_grants' => [], 'roles' => [], 'proxies' => [],
            'cross_schema_fks' => [], 'target_objects' => [], 'external_executable_objects' => [],
            'sessions' => [['ID' => 30, 'USER' => 'otra_app', 'DB' => 'otra_base']],
            'transactions' => [['id' => 30]]];
    }

    public function test_other_database_operations_and_admin_recovery_are_allowed_without_global_read_only(): void
    {
        CanitoProductionObserver::assertIsolation($this->report(), 20);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['shared_root'])]
    #[TestWith(['application_writer'])]
    #[TestWith(['global_executor'])]
    #[TestWith(['public_schema'])]
    #[TestWith(['cross_fk'])]
    #[TestWith(['unknown_transaction'])]
    #[TestWith(['root_locked'])]
    #[TestWith(['proxy_to_root'])]
    #[TestWith(['executor_role'])]
    #[TestWith(['outside_schema_grant'])]
    #[TestWith(['external_view'])]
    #[TestWith(['unattributed_session'])]
    #[TestWith(['replica'])]
    public function test_incomplete_scoped_isolation_stops_without_touching_the_server(string $problem): void
    {
        $report = $this->report();
        switch ($problem) {
            case 'shared_root': $report['sessions'][0]['USER'] = 'root';
                break;
            case 'application_writer': $report['schema_grants'][] = ['GRANTEE' => $report['accounts'][2]['grantee'], 'TABLE_SCHEMA' => 'farmacia', 'PRIVILEGE_TYPE' => 'UPDATE', 'IS_GRANTABLE' => 'NO'];
                break;
            case 'global_executor': $report['global_grants'][0]['GRANTEE'] = $report['accounts'][1]['grantee'];
                break;
            case 'public_schema': $report['schema_grants'][0]['GRANTEE'] = "'PUBLIC'@''";
                break;
            case 'cross_fk': $report['cross_schema_fks'][] = ['TABLE_SCHEMA' => 'otra_base'];
                break;
            case 'unknown_transaction': $report['transactions'][] = ['id' => 999];
                break;
            case 'root_locked': $report['accounts'][0]['locked'] = 'true';
                break;
            case 'proxy_to_root': $report['proxies'][] = ['User' => 'otra_app', 'Host' => '127.0.0.1', 'Proxied_user' => 'root', 'Proxied_host' => 'localhost'];
                break;
            case 'executor_role': $report['roles'][] = ['User' => 'canito_adecuacion', 'Role' => 'extra'];
                break;
            case 'outside_schema_grant': $report['schema_grants'][0]['TABLE_SCHEMA'] = 'otra_base';
                break;
            case 'external_view': $report['external_executable_objects'][] = ['kind' => 'VIEW'];
                break;
            case 'unattributed_session': $report['sessions'][0]['USER'] = 'system user';
                break;
            case 'replica': $report['replication_channels'][] = ['Slave_SQL_Running' => 'Yes'];
                break;
        }
        $this->expectException(RuntimeException::class);
        CanitoProductionObserver::assertIsolation($report, 20);
    }

    public function test_unrelated_orphan_proxy_is_reported_but_does_not_require_global_cleanup(): void
    {
        $report = $this->report();
        $report['proxies'][] = ['User' => 'root', 'Host' => 'localhost', 'Proxied_user' => 'cuenta_ausente', 'Proxied_host' => 'localhost'];
        CanitoProductionObserver::assertIsolation($report, 20);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['GRANT ALL ON *.* TO root', [], 1])]
    #[TestWith(['SET GLOBAL read_only = 1', [], 1])]
    #[TestWith(['FLUSH PRIVILEGES', [], 1])]
    #[TestWith(['DROP DATABASE farmacia', [], 1])]
    #[TestWith(['ALTER TABLE `otra_base`.`empleado` ADD x INT', [], 2])]
    #[TestWith(['ALTER TABLE `users` DROP INDEX users_email_unique', [], 6])]
    #[TestWith(['UPDATE `usuario` SET `password` = ?', ['unapproved'], 5])]
    #[TestWith(['ALTER TABLE `empleado` ADD x INT; DROP DATABASE farmacia', [], 2])]
    public function test_sql_outside_the_approved_scope_is_rejected(string $sql, array $bindings, int $stage): void
    {
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertWrite($sql, $bindings, $stage);
    }

    public function test_actual_rename_state_updates_and_single_ledger_write_are_allowed(): void
    {
        CanitoProduction::assertWrite('RENAME TABLE `detalle-venta` TO `detalle_venta`, `detalle_venta-lote` TO `detalle_venta_lote`', [], 1);
        CanitoProduction::assertWrite('update `usuario` set `estado` = ? where BINARY `estado` = ?', ['ACTIVO', 'Activo'], 5);
        CanitoProduction::assertWrite('insert into `migrations` (`migration`, `batch`) values (?, ?)', [CanitoSchemaAdequacy::definition()['stages'][0], 2], 1);
        $this->addToAssertionCount(3);
    }

    public function test_new_table_columns_indexes_fks_and_checks_compile_inside_the_sql_scope(): void
    {
        $connection = new MySqlConnection(static fn () => throw new LogicException('Offline'), 'offline', '', ['driver' => 'mysql']);
        $connection->setSchemaGrammar(new MariaDbGrammar($connection));
        foreach (['existencia_presentacion', 'movimiento_presentacion', 'detalle_movimiento_presentacion'] as $offset => $table) {
            $blueprint = new Blueprint($connection, $table, static function (Blueprint $blueprint) use ($table): void {
                $blueprint->create();
                CanitoSchemaAdequacy::defineApprovedColumns($blueprint, $table);
            });
            foreach ($blueprint->toSql() as $sql) {
                CanitoProduction::assertWrite($sql, [], 10 + $offset);
                $this->addToAssertionCount(1);
            }
            $definition = CanitoSchemaAdequacy::definition()['tables'][$table];
            foreach ($definition['checks'] as $name => $condition) {
                CanitoProduction::assertWrite("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$condition})", [], 10 + $offset);
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_direct_production_dispatch_cannot_run_an_operation_without_the_executor(): void
    {
        $original = getenv('CANITO_EXECUTION_MODE');
        putenv('CANITO_EXECUTION_MODE=PRODUCTION');
        $called = false;
        try {
            CanitoSchemaAdequacy::run('any.php', function () use (&$called): void {
                $called = true;
            }, static fn () => null);
            $this->fail('Se permitió una operación sin ejecutor.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ejecutor', $exception->getMessage());
            $this->assertFalse($called);
        } finally {
            putenv($original === false ? 'CANITO_EXECUTION_MODE' : 'CANITO_EXECUTION_MODE='.$original);
        }
    }

    public function test_missing_operational_proof_cannot_enable_ddl(): void
    {
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertOperations([], []);
    }

    public function test_previous_history_cannot_be_reordered_or_repeated(): void
    {
        $history = array_map(static fn (string $name): array => ['migration' => $name], CanitoSchemaAdequacy::definition()['baseline_migrations']);
        CanitoProduction::assertHistory($history, 0);
        $history[] = $history[0];
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertHistory($history, 0);
    }

    private function snapshotFixture(int $completed): array
    {
        $definition = CanitoSchemaAdequacy::definition();
        $names = array_merge(array_slice(array_keys($definition['tables']), 0, 25 + max(0, $completed - 9)), ['users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations']);
        $tables = [];
        foreach ($names as $name) {
            $tables[$name] = ['count' => in_array($name, array_slice(array_keys($definition['tables']), 25), true) ? 0 : 123,
                'physical_name' => $name, 'next_id' => 124, 'data_sha256' => hash('sha256', $name), 'ddl' => 'synthetic '.$name, 'ddl_exact' => 'synthetic '.$name];
        }
        $history = [];
        foreach (array_merge($definition['baseline_migrations'], array_slice($definition['stages'], 0, $completed)) as $index => $migration) {
            $history[] = ['id' => $index + 1, 'migration' => $migration, 'batch' => 1];
        }

        return ['database_defaults' => ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_general_ci'], 'tables' => $tables, 'history' => $history, 'states' => ['empleado' => ['ACTIVO'], 'rol' => ['ACTIVO'], 'usuario' => ['ACTIVO']],
            'constraints' => ['PRIMARY KEY' => count($tables), 'FOREIGN KEY' => 42, 'UNIQUE' => 27, 'CHECK' => 118]];
    }

    public function test_final_stage_preserves_dynamic_data_instead_of_using_laboratory_record_totals(): void
    {
        CanitoProduction::assertPreserved($this->snapshotFixture(11), $this->snapshotFixture(12), 12);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['password_hash'])]
    #[TestWith(['state'])]
    #[TestWith(['auxiliary_index'])]
    #[TestWith(['counter'])]
    #[TestWith(['missing_original_unique'])]
    #[TestWith(['nonempty_new_table'])]
    #[TestWith(['database_defaults'])]
    #[TestWith(['unexpected_rename'])]
    public function test_postconditions_reject_data_or_structure_loss(string $problem): void
    {
        $before = $this->snapshotFixture(11);
        $after = $this->snapshotFixture(12);
        switch ($problem) {
            case 'password_hash': $after['tables']['usuario']['data_sha256'] = hash('sha256', 'changed');
                break;
            case 'state': $after['states']['usuario'] = ['INACTIVO'];
                break;
            case 'auxiliary_index': $after['tables']['users']['ddl'] = 'changed';
                break;
            case 'counter': $after['tables']['empleado']['next_id']++;
                break;
            case 'missing_original_unique': $after['constraints']['UNIQUE'] = 25;
                break;
            case 'nonempty_new_table': $after['tables']['detalle_movimiento_presentacion']['count'] = 1;
                break;
            case 'database_defaults': $after['database_defaults']['collation'] = 'utf8mb4_unicode_ci';
                break;
            case 'unexpected_rename': $after['tables']['usuario']['physical_name'] = 'otro_usuario';
                break;
        }
        $this->expectException(RuntimeException::class);
        CanitoProduction::assertPreserved($before, $after, 12);
    }

    public function test_powershell_profiles_and_ast_without_starting_any_native_client(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$tokens = $null; $errors = $null
$null = [Management.Automation.Language.Parser]::ParseFile('__FILE__', [ref]$tokens, [ref]$errors)
if ($errors.Count -ne 0) { throw 'AST no válido' }
. '__FILE__'
Assert-CanitoNoReparseAncestor '__FILE__'
$credential = [pscredential]::new('root', (ConvertTo-SecureString 'OFFLINE\fake"secret' -AsPlainText -Force))
$profile = New-CanitoDumpOptions $credential
if ($profile -match 'local-infile|connect-timeout|MYSQL_PWD' -or $profile -notmatch 'port=3306' -or $profile -notmatch 'host=127.0.0.1') { throw 'Perfil de dump incorrecto' }
$restore = New-CanitoDumpOptions $credential 3317
if ($restore -notmatch 'port=3317') { throw 'Restauración no separada' }
try { New-CanitoDumpOptions $credential 3316; throw 'No rechazó 3316' } catch { if ($_.Exception.Message -eq 'No rechazó 3316') { throw } }
'OFFLINE_PROFILES_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', '-']);
        $process->setInput(str_replace('__FILE__', $file, $script));
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_PROFILES_OK', $process->getOutput());
    }

    public function test_production_dump_restore_and_verifier_arguments_remain_separate(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
$options='D:\private path\options with spaces.cnf'
$dump=@(Get-CanitoProductionDumpArguments $options)
if($dump[0] -cne "--defaults-file=$options" -or $dump[-1] -cne 'farmacia' -or $dump -cnotcontains '--single-transaction' -or $dump -cnotcontains '--skip-lock-tables' -or $dump -cnotcontains '--complete-insert' -or $dump -cnotcontains '--skip-extended-insert'){throw 'Argumentos del exportador mezclados'}
if(@($dump | Where-Object {$_ -match 'local-infile|connect-timeout|--password'}).Count){throw 'Opciones incompatibles del exportador'}
$client=@(Get-CanitoProductionRecoveryClientArguments $options)
if($client[0] -cne "--defaults-file=$options" -or $client -cnotcontains '--port=3317' -or $client -cnotcontains '--host=127.0.0.1' -or $client -cnotcontains '--local-infile=0' -or $client -cnotcontains '--connect-timeout=5' -or $client -cnotcontains '--skip-reconnect'){throw 'Cliente no aislado o argumentos mezclados'}
$snapshot='D:\private path\snapshot with spaces.json'
$verify=@(Get-CanitoProductionRestoreCheckArguments 'farmacia_recuperacion_20261115_190000' ('a'*64) $snapshot ('b'*64))
if($verify.Count -ne 4 -or $verify[0] -cne '--restore-check=farmacia_recuperacion_20261115_190000' -or $verify[2] -cne "--source-snapshot=$snapshot"){throw 'Argumentos del comprobador mezclados'}
$info=[Diagnostics.ProcessStartInfo]::new()
foreach($argument in $dump){$info.ArgumentList.Add($argument)}
if($info.ArgumentList.Count -ne $dump.Count -or $info.ArgumentList[0] -cne "--defaults-file=$options"){throw 'Se dividió el archivo privado con espacios'}
'OFFLINE_SEPARATE_ARGUMENTS_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_SEPARATE_ARGUMENTS_OK', $process->getOutput());
    }

    public function test_recovery_boolean_query_and_flags_reject_unknown_or_insecure_values(): void
    {
        $file = str_replace("'", "''", database_path('canito_production_operations.ps1'));
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
$query=Get-CanitoProductionRecoveryIdentityQuery 'farmacia_recuperacion_20261115_190000'
foreach($variable in @('read_only','skip_grant_tables')){
 $sql=Get-CanitoProductionRecoveryFlagSql $variable
 if(!$query.Contains($sql) -or !$sql.Contains("WHEN BINARY 'ON' THEN 1") -or !$sql.Contains("WHEN BINARY 'OFF' THEN 0") -or !$sql.Contains('ELSE NULL END')){throw 'Conversión binaria no estricta'}
}
Assert-CanitoProductionRecoveryFlags ('{"read_only":1,"skip_grants":0}' | ConvertFrom-Json)
foreach($json in @('{"read_only":0,"skip_grants":0}','{"read_only":1,"skip_grants":1}','{"read_only":null,"skip_grants":0}','{"read_only":1,"skip_grants":null}','{"read_only":"ON","skip_grants":"OFF"}','{"read_only":"1","skip_grants":"0"}','{"read_only":true,"skip_grants":false}','{"read_only":1.0,"skip_grants":0}','{"read_only":1}')){
 $rejected=$false
 try{Assert-CanitoProductionRecoveryFlags ($json | ConvertFrom-Json)}catch{$rejected=$true}
 if(!$rejected){throw 'Se aceptó un indicador inseguro o desconocido'}
}
$rejected=$false
try{Get-CanitoProductionRecoveryIdentityQuery 'farmacia' | Out-Null}catch{$rejected=$true}
if(!$rejected){throw 'Se aceptó la base original como destino'}
$rejected=$false
try{Get-CanitoProductionRecoveryFlagSql 'read_only; SET GLOBAL read_only=0' | Out-Null}catch{$rejected=$true}
if(!$rejected){throw 'Se aceptó una expresión ajena a los dos indicadores'}
'OFFLINE_STRICT_BOOLEAN_FLAGS_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_STRICT_BOOLEAN_FLAGS_OK', $process->getOutput());
    }

    private function reportWithSystemAccount(): array
    {
        $report = $this->report();
        $report['accounts'][] = ['User' => 'mariadb.sys', 'Host' => 'localhost', 'grantee' => "'mariadb.sys'@'localhost'", 'locked' => '1', 'is_role' => 'N', 'max_user_connections' => 0];
        $report['global_grants'][] = ['GRANTEE' => "'mariadb.sys'@'localhost'", 'PRIVILEGE_TYPE' => 'USAGE', 'IS_GRANTABLE' => 'NO'];
        $report['table_grants'][] = ['User' => 'mariadb.sys', 'Host' => 'localhost', 'Db' => 'mysql', 'Table_name' => 'global_priv', 'privileges' => 'Select,Delete'];
        $report['system_user_view'] = [['TABLE_NAME' => 'user', 'DEFINER' => 'mariadb.sys@localhost', 'SECURITY_TYPE' => 'DEFINER']];

        return $report;
    }

    public function test_builtin_locked_definer_is_not_mistaken_for_an_external_writer(): void
    {
        CanitoProductionObserver::assertIsolation($this->reportWithSystemAccount(), 20);
        $this->addToAssertionCount(1);
    }

    #[TestWith(['unlocked'])]
    #[TestWith(['other_table'])]
    #[TestWith(['other_privilege'])]
    #[TestWith(['extra_grant'])]
    #[TestWith(['view_definer'])]
    #[TestWith(['role'])]
    #[TestWith(['proxy'])]
    #[TestWith(['session'])]
    public function test_builtin_exception_never_allows_login_inheritance_or_additional_writes(string $problem): void
    {
        $report = $this->reportWithSystemAccount();
        $last = array_key_last($report['accounts']);
        switch ($problem) {
            case 'unlocked': $report['accounts'][$last]['locked'] = 'false';
                break;
            case 'other_table': $report['table_grants'][0]['Table_name'] = 'db';
                break;
            case 'other_privilege': $report['table_grants'][0]['privileges'] = 'Select,Delete,Update';
                break;
            case 'extra_grant': $report['schema_grants'][] = ['GRANTEE' => "'mariadb.sys'@'localhost'", 'TABLE_SCHEMA' => 'farmacia', 'PRIVILEGE_TYPE' => 'SELECT', 'IS_GRANTABLE' => 'NO'];
                break;
            case 'view_definer': $report['system_user_view'][0]['DEFINER'] = 'root@localhost';
                break;
            case 'role': $report['roles'][] = ['User' => 'otra_app', 'Role' => 'mariadb.sys'];
                break;
            case 'proxy': $report['proxies'][] = ['User' => 'otra_app', 'Host' => '127.0.0.1', 'Proxied_user' => 'mariadb.sys', 'Proxied_host' => 'localhost'];
                break;
            case 'session': $report['sessions'][] = ['ID' => 99, 'USER' => 'mariadb.sys', 'DB' => 'otra_base'];
                break;
        }
        $this->expectException(RuntimeException::class);
        CanitoProductionObserver::assertIsolation($report, 20);
    }

    public function test_restoration_snapshot_keeps_exact_fk_targets_and_physical_table_names(): void
    {
        $snapshots = [];
        foreach (['detalle-venta', 'detalle_venta'] as $target) {
            $connection = Mockery::mock(MySqlConnection::class);
            $connection->shouldReceive('select')->andReturnUsing(static function (string $sql): array {
                if (str_contains($sql, 'information_schema.TABLES')) {
                    return [(object) ['name' => 'detalle_venta-lote', 'next_id' => 1]];
                }
                if (str_contains($sql, 'information_schema.KEY_COLUMN_USAGE')) {
                    return [(object) ['name' => 'id_detalle_venta_lote']];
                }
                if (str_contains($sql, 'information_schema.TABLE_CONSTRAINTS')) {
                    return [(object) ['kind' => 'PRIMARY KEY', 'total' => 1]];
                }
                if (str_starts_with($sql, 'SELECT *')) {
                    return [];
                }
                throw new LogicException('Consulta fuera de esta instantánea offline.');
            });
            $connection->shouldReceive('selectOne')->andReturnUsing(static fn (string $sql): object => str_contains($sql, 'information_schema.SCHEMATA')
                ? (object) ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_general_ci']
                : (object) ['Table' => 'detalle_venta-lote', 'Create Table' => 'CREATE TABLE `detalle_venta-lote` (FOREIGN KEY (`id_detalle_venta`) REFERENCES `'.$target.'` (`id_detalle_venta`))']);
            $snapshots[] = CanitoProduction::snapshot($connection);
        }
        $this->assertSame('detalle_venta-lote', $snapshots[0]['tables']['detalle_venta_lote']['physical_name']);
        $this->assertSame($snapshots[0]['tables']['detalle_venta_lote']['ddl'], $snapshots[1]['tables']['detalle_venta_lote']['ddl']);
        $this->assertNotSame($snapshots[0]['tables']['detalle_venta_lote']['ddl_exact'], $snapshots[1]['tables']['detalle_venta_lote']['ddl_exact']);
        $this->assertNotSame($snapshots[0], $snapshots[1]);
    }

    public function test_state_normalization_updates_only_estado_without_rehashing_passwords(): void
    {
        DB::shouldReceive('transaction')->once()->andReturnUsing(static fn (\Closure $callback) => $callback());
        foreach (['empleado', 'rol', 'usuario'] as $table) {
            $query = Mockery::mock();
            DB::shouldReceive('table')->once()->with($table)->andReturn($query);
            $query->shouldReceive('whereRaw')->once()->with('BINARY `estado` = ?', ['Activo'])->andReturnSelf();
            $query->shouldReceive('update')->once()->with(['estado' => 'ACTIVO'])->andReturn(1);
        }
        DB::shouldReceive('select')->andReturn([(object) ['name' => 'estado', 'collation' => 'utf8mb4_bin']]);
        DB::shouldReceive('statement')->never();
        CanitoSchemaAdequacy::normalizeStates();
        $this->addToAssertionCount(1);
    }

    public function test_recovery_3317_configuration_is_validated_offline_and_cannot_start_a_server(): void
    {
        $directory = str_replace("'", "''", database_path());
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$tokens = $null; $errors = $null
$file = '__DIRECTORY__/canito_recovery_preparation.ps1'
$null = [Management.Automation.Language.Parser]::ParseFile($file, [ref]$tokens, [ref]$errors)
if ($errors.Count -ne 0) { throw 'Sintaxis de preparación no válida' }
. $file
$settings = Get-CanitoRecoverySettings
$configuration = Get-Content -LiteralPath $settings.Template -Raw
Assert-CanitoRecoveryConfigurationText $configuration
$generated = $configuration + "`n[mysqld]`ndatadir=D:\canito_mariadb_recuperacion\data`nport=3317`n[client]`nport=3317`nplugin-dir=D:\canito_mariadb_recuperacion\runtime\lib\plugin`n"
Assert-CanitoRecoveryGeneratedIniText $generated
$invalid = @(
    $configuration.Replace('port=3317','port=3306'),
    $configuration.Replace('bind-address=127.0.0.1','bind-address=0.0.0.0'),
    $configuration.Replace('datadir=D:/canito_mariadb_recuperacion/data','datadir=D:/xampp/mysql/data'),
    ($configuration + "`n!include D:/xampp/mysql/bin/my.ini`n"),
    ($configuration + "`nshared-memory=OFF`n"),
    ($configuration + "`nport=3317`n")
)
foreach ($text in $invalid) {
    $rejected = $false
    try { Assert-CanitoRecoveryConfigurationText $text } catch { $rejected = $true }
    if (-not $rejected) { throw 'Aceptó una configuración insegura' }
}
$rejected = $false
try { Assert-CanitoRecoveryGeneratedIniText ($generated + "`nconnect-timeout=5`n") } catch { $rejected = $true }
if (-not $rejected) { throw 'Aceptó una opción generada no autorizada' }
$commands = Get-CanitoRecoveryFutureCommands
if ($commands.Count -ne 5 -or $commands[4].Command -notmatch '--defaults-file=D:/canito_mariadb_recuperacion/canito-recovery.ini --console$') { throw 'Plan de recuperación no fijado' }
'OFFLINE_RECOVERY_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__DIRECTORY__', $directory, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_RECOVERY_OK', $process->getOutput());
    }
}
