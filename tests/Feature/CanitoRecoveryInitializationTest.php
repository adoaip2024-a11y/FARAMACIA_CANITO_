<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class CanitoRecoveryInitializationTest extends TestCase
{
    public function test_resume_switch_normalizer_accepts_only_exact_mariadb_values(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $source = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', ". '$file' -LibraryOnly; & (Get-Module CanitoRecoveryOperations) { Get-RecoverySwitchNormalizerPhp }"]);
        $source->mustRun();
        $script = <<<'PHP'
foreach ([[1, 1], ['1', 1], ['ON', 1], [0, 0], ['0', 0], ['OFF', 0]] as [$value, $expected]) {
    if ($normalizeSwitch($value) !== $expected) {
        throw new RuntimeException('No se normalizó un indicador admitido.');
    }
}
foreach ([null, true, false, 1.0, 0.0, 'ON ', ' OFF', 'on', 'off', '', 'yes', 2, []] as $value) {
    $rejected = false;
    try {
        $normalizeSwitch($value);
    } catch (RuntimeException) {
        $rejected = true;
    }
    if (! $rejected) {
        throw new RuntimeException('Se aceptó un indicador desconocido.');
    }
}
echo 'OFFLINE_RESUME_SWITCHES_OK';
PHP;
        $process = new Process([PHP_BINARY, '-r', $source->getOutput()."\n".$script]);
        $process->mustRun();
        $this->assertSame('OFFLINE_RESUME_SWITCHES_OK', $process->getOutput());
        $this->assertStringContainsString("\$r['read_only']=\$normalizeSwitch(\$r['read_only']);\$r['skip_grants']=\$normalizeSwitch(\$r['skip_grants']);", file_get_contents(dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1'));
    }

    public function test_existing_recovery_database_and_resume_plan_are_checked_without_starting_servers(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_preparation.ps1');
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__'
$known=(Get-CanitoRecoverySettings).PreservedDatabase
$future='farmacia_recuperacion_20261115_190000'
$system=@('information_schema','mysql','performance_schema','sys')
Assert-CanitoRecoverySchemas @('sys',$known,'mysql',$future,'performance_schema','information_schema') @($known,$future)
foreach($schemas in @($system,($system+@($known,'farmacia')),($system+@($known,'farmacia_verificacion_20261109_164129')),($system+@($known+'x')),($system+@($known,$known)))){
 $rejected=$false
 try{Assert-CanitoRecoverySchemas $schemas @($known)}catch{$rejected=$true}
 if(!$rejected){throw 'Se aceptó perder la copia conservada o una base no autorizada'}
}
$dirs=@('mysql','performance_schema','sys',$known)
$plan=Get-CanitoRecoveryResumePlan $dirs $true $true
if($plan.Action -cne 'Resume' -or $plan.InitializationAllowed -ne $false -or $plan.ExpectedRecoveryDatabases -cnotcontains $known -or $plan.ServerArguments.Count -ne 1 -or $plan.ServerArguments[0] -cne '--defaults-file=D:/canito_mariadb_recuperacion/canito-recovery.ini'){throw 'Plan no limitado a reanudación'}
foreach($scenario in @('missing_database','missing_initialization','missing_credential','unexpected_directory')){
 $candidate=$dirs;$initialized=$true;$credential=$true
 switch($scenario){
  'missing_database'{$candidate=@('mysql','performance_schema','sys')}
  'missing_initialization'{$initialized=$false}
  'missing_credential'{$credential=$false}
  'unexpected_directory'{$candidate=$dirs+@('farmacia')}
 }
 $rejected=$false
 try{$null=Get-CanitoRecoveryResumePlan $candidate $initialized $credential}catch{$rejected=$true}
 if(!$rejected){throw 'La reanudación aceptó un estado que exigiría reinicialización o reparación'}
}
$commands=@(Get-CanitoRecoveryResumeCommands)
if($commands.Count -ne 2 -or $commands[0].Command -notmatch '-Action Resume$' -or $commands[1].Command -notmatch '-Action Verify$' -or ($commands.Command -join ' ') -match 'Initialize|install-db|bootstrap'){throw 'Comandos no seguros de reanudación'}
'OFFLINE_RESUME_PRESERVATION_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_RESUME_PRESERVATION_OK', $process->getOutput());
    }

    public function test_production_pid_is_discovered_again_and_only_compared_within_the_same_start(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__' -LibraryOnly
$module=Get-Module CanitoRecoveryOperations
& $module {
 function script:Get-NetTCPConnection {param($State,$LocalPort) if($LocalPort -ne 3306){throw 'Puerto fuera del mock'};[pscustomobject]@{OwningProcess=$script:OfflinePID;LocalAddress='127.0.0.1';LocalPort=3306}}
 function script:Get-CimInstance {
  param($ClassName,$Filter)
  if($Filter -cne ('ProcessId = '+$script:OfflinePID)){throw 'Filtro PID antiguo'}
  if($ClassName -ceq 'Win32_Process'){return [pscustomobject]@{ExecutablePath='D:\xampp\mysql\bin\mysqld.exe';CreationDate=[datetime]'2026-11-15T15:00:00'}}
  if($ClassName -ceq 'Win32_Service'){return [pscustomobject]@{Name='mysql';State='Running';StartMode='Manual';ProcessId=$script:OfflinePID;PathName='D:\xampp\mysql\bin\mysqld.exe'}}
  throw 'Inventario no autorizado'
 }
 function script:Invoke-RecoveryNative {throw 'La identidad de producción no puede lanzar PHP ni SQL'}
 function script:Get-Content {param($LiteralPath,[switch]$Raw) if($LiteralPath -cne 'D:/xampp/mysql/data/mysql.pid'){throw 'Archivo fuera del mock'};[string]$script:OfflinePID}
 foreach($currentPid in @(25984,39111)){
  $script:OfflinePID=$currentPid
  $before=Read-RecoveryOriginalIdentity
  $after=Read-RecoveryOriginalIdentity
  if($before.PID -ne $currentPid -or $before.Source -cne 'WINDOWS_ONLY' -or $before.Services.Count -ne 1){throw 'PID o servicios no descubiertos mediante Windows'}
  Assert-RecoveryOriginalProcessUnchanged $before $after
  foreach($change in @('PID','Created','Executable','PIDFile','Listeners','Services','Source')){
   $altered=$after | ConvertTo-Json -Depth 8 | ConvertFrom-Json
   switch($change){
    'PID'{$altered.PID=$currentPid+1}
    'Created'{$altered.Created='2026-11-15T16:00:00'}
    'Executable'{$altered.Executable='D:\canito_mariadb_ensayo\runtime\bin\mariadbd.exe'}
    'PIDFile'{$altered.PIDFile='D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid'}
    'Listeners'{$altered.Listeners[0].LocalPort=3317}
    'Services'{$altered.Services[0].State='Stopped'}
    'Source'{$altered.Source='SQL'}
   }
   $rejected=$false
   try{Assert-RecoveryOriginalProcessUnchanged $before $altered}catch{$rejected=$true}
   if(!$rejected){throw 'No se detectó cambio de proceso o identidad durante el arranque'}
  }
 }
}
'OFFLINE_DYNAMIC_PID_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_DYNAMIC_PID_OK', $process->getOutput());
    }

    public function test_sql_policy_rejects_every_target_except_the_exact_authorized_recovery_database(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $source = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', ". '$file' -LibraryOnly; & (Get-Module CanitoRecoveryOperations) { Get-RecoverySqlPolicyPhp }"]);
        $source->mustRun();
        $script = <<<'PHP'
$valid = ['host' => '127.0.0.1', 'port' => 3317, 'database' => 'farmacia_recuperacion_20261127_003811', 'username' => 'root', 'password' => 'OFFLINE_SYNTHETIC_ONLY'];
if ($recoveryDsn($valid) !== 'mysql:host=127.0.0.1;port=3317;dbname=farmacia_recuperacion_20261127_003811;charset=utf8mb4') {
    throw new RuntimeException('DSN no limitado al destino aprobado.');
}
foreach ([['port', 3306], ['port', 3316], ['port', '3317'], ['port', null], ['host', 'localhost'], ['host', '::1'], ['database', 'farmacia'], ['database', 'otra_copia'], ['database', 'farmacia_recuperacion_20261127_003811;port=3306'], ['username', 'otra_cuenta'], ['password', '']] as [$field, $value]) {
    $rejected = false;
    try {
        $recoveryDsn(array_replace($valid, [$field => $value]));
    } catch (RuntimeException) {
        $rejected = true;
    }
    if (! $rejected) {
        throw new RuntimeException('Se aceptó un destino o credencial no autorizado.');
    }
}
echo 'OFFLINE_SQL_TARGET_OK';
PHP;
        $process = new Process([PHP_BINARY, '-r', $source->getOutput()."\n".$script]);
        $process->mustRun();
        $this->assertSame('OFFLINE_SQL_TARGET_OK', $process->getOutput());
    }

    public function test_native_php_launcher_rejects_alternate_sql_scripts_and_insecure_arguments(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
. '__FILE__' -LibraryOnly
& (Get-Module CanitoRecoveryOperations) {
 $target=Get-RecoverySqlTarget
 Assert-RecoverySqlTarget $target.Host $target.Port $target.Database $target.Username
 foreach($candidate in @(
  @('127.0.0.1',3306,$target.Database,'root'),
  @('127.0.0.1',3316,$target.Database,'root'),
  @('localhost',3317,$target.Database,'root'),
  @('127.0.0.1',3317,'farmacia','root'),
  @('127.0.0.1',3317,$target.Database,'another_user')
 )){
  $rejected=$false
  try{Assert-RecoverySqlTarget $candidate[0] $candidate[1] $candidate[2] $candidate[3]}catch{$rejected=$true}
  if(!$rejected){throw 'Destino PowerShell no autorizado aceptado'}
 }
 $arguments=@(Get-RecoveryIdentityArguments)
 $info=New-RecoveryProcessInfo 'D:\xampp\php\php.exe' $arguments
 if($info.UseShellExecute -or !$info.RedirectStandardInput -or $info.Environment.ContainsKey('MYSQL_PWD')){throw 'Protección del ejecutor perdida'}
 foreach($scenario in @('production_dsn','other_database','disabled_exception_protection','alternate_script','missing_arguments')){
  $changed=@($arguments)
  switch($scenario){
   'production_dsn'{$changed[-1]=$changed[-1].Replace('port=3317','port=3306')}
   'other_database'{$changed[-1]=$changed[-1].Replace($target.Database,'farmacia')}
   'disabled_exception_protection'{$changed[1]='zend.exception_ignore_args=0'}
   'alternate_script'{$changed[-1]='new PDO("mysql:host=127.0.0.1;port=3306;dbname=farmacia");'}
   'missing_arguments'{$changed=@('-r',$changed[-1])}
  }
  $rejected=$false
  try{$null=New-RecoveryProcessInfo 'D:\xampp\php\php.exe' $changed}catch{$rejected=$true}
  if(!$rejected){throw ('El ejecutor aceptó PHP fuera del alcance: '+$scenario)}
 }
}
'OFFLINE_LAUNCHER_ISOLATION_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_LAUNCHER_ISOLATION_OK', $process->getOutput());
    }

    public function test_resume_and_verify_call_graphs_preserve_guards_without_production_sql_or_initialization(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $script = <<<'POWERSHELL'
$ErrorActionPreference='Stop'
$tokens=$null;$errors=$null
$ast=[Management.Automation.Language.Parser]::ParseFile('__FILE__',[ref]$tokens,[ref]$errors)
if($errors.Count){throw 'Sintaxis PowerShell inválida'}
. '__FILE__' -LibraryOnly
$functions=@{}
foreach($function in $ast.FindAll({param($node) $node -is [Management.Automation.Language.FunctionDefinitionAst]},$true)){$functions[$function.Name]=$function}
foreach($root in @('Start-RecoveryInstance','Test-RecoveryRunning')){
 $queue=[Collections.Generic.Queue[string]]::new();$queue.Enqueue($root)
 $seen=[Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
 while($queue.Count){
  $name=$queue.Dequeue()
  if(!$seen.Add($name)){continue}
  foreach($command in $functions[$name].Body.FindAll({param($node) $node -is [Management.Automation.Language.CommandAst]},$true)){
   $called=$command.GetCommandName()
   if($null -ne $called -and $functions.ContainsKey($called)){$queue.Enqueue($called)}
  }
 }
 foreach($required in @('Read-RecoveryOriginalIdentity','Read-RecoveryIdentity','Read-RecoveryCredential','Assert-RecoveryAcl','Assert-RecoveryTreeAcl','Assert-RecoveryRuntime','Assert-RecoveryProtectedFiles','Assert-RecoverySqlTarget','New-RecoveryProcessInfo')){
  if(!$seen.Contains($required)){throw ('Guard no alcanzable: '+$root+' '+$required)}
 }
 foreach($forbidden in @('Initialize-RecoveryInstance','New-RecoveryCredential','Get-RecoveryBootstrapSql')){
  if($seen.Contains($forbidden)){throw ('Ruta de reinicialización alcanzable: '+$forbidden)}
 }
}
$local=$functions['Read-RecoveryOriginalIdentity'].Body.Extent.Text
if($local -match '\bPDO\b|Invoke-RecoveryNative|Dotenv|DB_PASSWORD|\bSELECT\s|php\.exe' -or $local -notmatch 'Win32_Process' -or $local -notmatch 'Win32_Service'){throw 'La comprobación original no es exclusivamente de Windows'}
$identity=& (Get-Module CanitoRecoveryOperations) { Get-RecoveryIdentityPhp }
if($identity -match 'mysql:[^\r\n]*port=3306|Dotenv|CanitoProductionApplicationProfile|bootstrap/app.php' -or $identity -notmatch 'DATABASE\(\) AS db' -or $identity -notmatch "read_only'\]!==1" -or $identity -notmatch "skip_grants'\]!==0"){throw 'Identidad SQL no aislada o controles perdidos'}
if($functions['Start-RecoveryInstance'].Body.Extent.Text -notmatch 'if \(\$Resume\)' -or $functions['Start-RecoveryInstance'].Body.Extent.Text -notmatch 'Get-CanitoRecoveryResumePlan'){throw 'No se conserva el plan de reanudación sin inicializar'}
'OFFLINE_CALL_GRAPHS_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace('__FILE__', $file, $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_CALL_GRAPHS_OK', $process->getOutput());
    }

    public function test_identity_verifier_checks_the_real_database_and_security_properties_with_a_network_free_pdo_double(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $source = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', ". '$file' -LibraryOnly; & (Get-Module CanitoRecoveryOperations) { Get-RecoveryIdentityPhp }"]);
        $source->mustRun();
        $parser = new Process([PHP_BINARY, '-r', 'token_get_all("<?php\n".stream_get_contents(STDIN), TOKEN_PARSE); echo "IDENTITY_PHP_SYNTAX_OK";']);
        $parser->setInput($source->getOutput());
        $parser->mustRun();
        $this->assertSame('IDENTITY_PHP_SYNTAX_OK', $parser->getOutput());
        $fixture = <<<'PHP'
namespace CanitoRecoveryOffline;
use RuntimeException;
use Throwable;
$fixtureIdentity = ['version' => '10.11.16-MariaDB', 'port' => 3317, 'server_id' => 3317,
    'read_only' => 'ON', 'skip_grants' => 'OFF', 'account' => 'root@127.0.0.1',
    'bind_address' => '127.0.0.1', 'db' => 'farmacia_recuperacion_20261127_003811',
    'datadir' => 'D:/canito_mariadb_recuperacion/data/', 'basedir' => 'D:/canito_mariadb_recuperacion/runtime/',
    'plugin_dir' => 'D:/canito_mariadb_recuperacion/runtime/lib/plugin/',
    'pid_file' => 'D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid'];
final class PDO {
    public const ATTR_ERRMODE = 3, ERRMODE_EXCEPTION = 2, ATTR_TIMEOUT = 4, MYSQL_ATTR_LOCAL_INFILE = 8, FETCH_ASSOC = 2, FETCH_COLUMN = 7;
    public function __construct(string $dsn, string $username, string $password, array $options) {
        if ($dsn !== 'mysql:host=127.0.0.1;port=3317;dbname=farmacia_recuperacion_20261127_003811;charset=utf8mb4'
            || $username !== 'root' || $password !== 'OFFLINE_SYNTHETIC_ONLY') { throw new RuntimeException('Destino inesperado en el doble offline.'); }
    }
    public function query(string $sql): Statement { return new Statement($sql); }
}
final class Statement {
    public function __construct(private string $sql) {}
    public function fetch(int $mode): array { return $GLOBALS['fixtureIdentity']; }
    public function fetchAll(int $mode): array {
        if (str_contains($this->sql, 'information_schema.SCHEMATA')) { return ['information_schema', 'mysql', 'performance_schema', 'sys', 'farmacia_recuperacion_20261127_003811']; }
        if (str_contains($this->sql, 'mysql.global_priv')) { return [['User' => 'root', 'Host' => '127.0.0.1', 'locked' => 'false'], ['User' => 'mariadb.sys', 'Host' => 'localhost', 'locked' => 'true']]; }
        throw new RuntimeException('Consulta no prevista en el doble offline.');
    }
    public function fetchColumn(): int { return 31; }
}
PHP;
        $scenarios = [
            'valid' => null,
            'wrong_version' => ['version', '10.11.15-MariaDB'],
            'production_port' => ['port', 3306],
            'wrong_server_id' => ['server_id', 1],
            'read_only_disabled' => ['read_only', 'OFF'],
            'grants_disabled' => ['skip_grants', 'ON'],
            'wrong_account' => ['account', 'root@localhost'],
            'remote_listener' => ['bind_address', '0.0.0.0'],
            'production_database' => ['db', 'farmacia'],
            'different_recovery_database' => ['db', 'farmacia_recuperacion_20261115_190000'],
            'wrong_datadir' => ['datadir', 'D:/xampp/mysql/data/'],
            'wrong_basedir' => ['basedir', 'D:/xampp/mysql/'],
            'wrong_plugins' => ['plugin_dir', 'D:/xampp/mysql/lib/plugin/'],
            'wrong_pid_file' => ['pid_file', 'D:/xampp/mysql/data/mysql.pid'],
        ];
        foreach ($scenarios as $name => $mutation) {
            $change = $mutation === null ? '' : '$fixtureIdentity['.var_export($mutation[0], true).'] = '.var_export($mutation[1], true).';';
            $process = new Process([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-r', $fixture."\n".$change."\n".$source->getOutput()]);
            $process->setInput(json_encode(['host' => '127.0.0.1', 'port' => 3317, 'database' => 'farmacia_recuperacion_20261127_003811', 'username' => 'root', 'password' => 'OFFLINE_SYNTHETIC_ONLY'], JSON_THROW_ON_ERROR));
            $process->run();

            $this->assertSame($mutation === null ? 0 : 1, $process->getExitCode(), $name);
            if ($mutation === null) {
                $identity = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
                $this->assertSame('farmacia_recuperacion_20261127_003811', $identity['db']);
                $this->assertSame(1, $identity['read_only']);
                $this->assertSame(0, $identity['skip_grants']);
            } else {
                $this->assertSame('RECOVERY_IDENTITY_OR_SECURITY_FAILED', $process->getErrorOutput(), $name);
                $this->assertSame('', $process->getOutput(), $name);
            }
        }
    }

    public function test_initializer_scope_security_and_bootstrap_offline_without_starting_mariadb(): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $expected = '*'.strtoupper(sha1(sha1(str_repeat('x', 64), true)));
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$tokens = $null; $errors = $null
$null = [Management.Automation.Language.Parser]::ParseFile('__FILE__', [ref]$tokens, [ref]$errors)
if ($errors.Count -ne 0) { throw 'Sintaxis inválida' }
$before = Test-Path -LiteralPath 'D:\canito_mariadb_recuperacion'
. '__FILE__' -LibraryOnly
$files = Get-RecoverySystemScripts
if ($files.Count -ne 5 -or $files -contains 'mysql_test_db.sql' -or $files -notcontains 'mysql_sys_schema.sql') { throw 'Scripts de sistema incorrectos' }
$sql = Get-RecoveryCredentialSql ('x' * 64)
if (-not $sql.Contains('__VERIFIER__') -or $sql -notmatch '549755813887' -or $sql -match 'GRANT |REVOKE |CREATE DATABASE|3316|3306') { throw 'Bootstrap de credencial no limitado a sistema nuevo' }
$info = New-RecoveryProcessInfo 'D:\canito_mariadb_recuperacion\runtime\bin\mariadbd.exe' @('--defaults-file=D:/canito_mariadb_recuperacion/canito-recovery.ini','--bootstrap','--skip-networking','--console')
if ($info.UseShellExecute -or -not $info.CreateNoWindow -or $info.Environment.ContainsKey('MYSQL_PWD') -or $info.Environment['PATH'] -match 'xampp') { throw 'Entorno nativo no aislado' }
foreach ($args in @(@('--password=synthetic'),@('--service=synthetic'),@('--install'),@('--port=3306'))) {
 $rejected = $false
 try { $null = New-RecoveryProcessInfo 'D:\canito_mariadb_recuperacion\runtime\bin\mariadbd.exe' $args } catch { $rejected = $true }
 if (-not $rejected) { throw 'Aceptó un argumento no autorizado' }
}
$rejected = $false
try { $null = Assert-RecoveryPath 'D:\canito_mariadb_recuperacion\..\xampp\mysql\data' } catch { $rejected = $true }
if (-not $rejected) { throw 'Aceptó una ruta ajena' }
$acl = New-RecoveryAcl -Directory
$rules = @($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
if (-not $acl.AreAccessRulesProtected -or $rules.Count -ne 2) { throw 'ACL no privada' }
$bytes = [Text.Encoding]::UTF8.GetBytes('OFFLINE_SYNTHETIC_ONLY')
$encrypted = [Security.Cryptography.ProtectedData]::Protect($bytes,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)
$plain = [Security.Cryptography.ProtectedData]::Unprotect($encrypted,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)
if ([Text.Encoding]::UTF8.GetString($plain) -cne 'OFFLINE_SYNTHETIC_ONLY') { throw 'DPAPI no conserva datos' }
if ((Test-Path -LiteralPath 'D:\canito_mariadb_recuperacion') -ne $before) { throw 'La prueba alteró el directorio real' }
'OFFLINE_INITIALIZATION_SECURITY_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace(['__FILE__', '__VERIFIER__'], [$file, $expected], $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_INITIALIZATION_SECURITY_OK', $process->getOutput());
    }

    #[TestWith(['private_directory'])]
    #[TestWith(['private_file'])]
    #[TestWith(['everyone'])]
    #[TestWith(['authenticated_users'])]
    #[TestWith(['users_group'])]
    #[TestWith(['administrators_group'])]
    #[TestWith(['wrong_owner'])]
    #[TestWith(['inheritance_enabled'])]
    #[TestWith(['missing_system'])]
    #[TestWith(['insufficient_rights'])]
    #[TestWith(['deny_entry'])]
    public function test_acl_validation_uses_real_rules_and_rejects_unsafe_descriptors(string $scenario): void
    {
        $file = str_replace("'", "''", dirname(__DIR__, 2).'/database/canito_recovery_operations.ps1');
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$before = Test-Path -LiteralPath 'D:\canito_mariadb_recuperacion'
. '__FILE__' -LibraryOnly
$scenario = '__SCENARIO__'
$directory = $scenario -ne 'private_file'
$acl = New-RecoveryAcl -Directory:$directory
$owner = [Security.Principal.WindowsIdentity]::GetCurrent().User
$system = [Security.Principal.SecurityIdentifier]::new('S-1-5-18')
$rules = @($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
if ($rules.Count -ne 2 -or -not $acl.AreAccessRulesProtected -or $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne $owner.Value) { throw 'Descriptor privado inicial incorrecto' }
$expectedInheritance = if ($directory) { [Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit' } else { [Security.AccessControl.InheritanceFlags]::None }
foreach ($rule in $rules) {
 if ($rule.IdentityReference.Value -notin @($owner.Value,$system.Value) -or $rule.FileSystemRights -ne 'FullControl' -or $rule.AccessControlType -ne 'Allow' -or $rule.IsInherited -or $rule.InheritanceFlags -ne $expectedInheritance -or $rule.PropagationFlags -ne 'None') { throw 'Regla privada inicial incorrecta' }
}
$additional = switch ($scenario) {
 'everyone' { 'S-1-1-0' }
 'authenticated_users' { 'S-1-5-11' }
 'users_group' { 'S-1-5-32-545' }
 'administrators_group' { 'S-1-5-32-544' }
}
if ($additional) {
 $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($additional),'ReadAndExecute','None','None','Allow'))
}
switch ($scenario) {
 'wrong_owner' { $acl.SetOwner([Security.Principal.SecurityIdentifier]::new('S-1-5-32-544')) }
 'inheritance_enabled' { $acl.SetAccessRuleProtection($false,$false) }
 'missing_system' { foreach ($rule in $rules) { if ($rule.IdentityReference.Value -eq $system.Value) { $acl.RemoveAccessRuleSpecific($rule) } } }
 'insufficient_rights' {
  foreach ($rule in $rules) { if ($rule.IdentityReference.Value -eq $owner.Value) { $acl.RemoveAccessRuleSpecific($rule) } }
  $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($owner,'ReadAndExecute','None','None','Allow'))
 }
 'deny_entry' { $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($owner,'Read','None','None','Deny')) }
}
$accepted = $false
$module = Get-Module CanitoRecoveryOperations
try {
 & $module {
  param($candidate)
  $script:AclFixtureForOfflineTest = $candidate
  function script:Get-Acl {
   param([string]$LiteralPath)
   if ($LiteralPath -cne 'D:\canito_mariadb_recuperacion\acl-offline-only') { throw 'Consulta de ACL fuera del mock' }
   return $script:AclFixtureForOfflineTest
  }
  Assert-RecoveryAcl -Path 'D:\canito_mariadb_recuperacion\acl-offline-only'
 } $acl
 $accepted = $true
} catch {
 if ($_.Exception.Message -notmatch 'Propietario o herencia|ACL de recuperación demasiado amplia|ACL privada incompleta') { throw }
}
$expectedAccepted = $scenario -in @('private_directory','private_file')
if ($accepted -ne $expectedAccepted) { throw ('Resultado incorrecto para ACL: ' + $scenario) }
if ((Test-Path -LiteralPath 'D:\canito_mariadb_recuperacion') -ne $before) { throw 'El test alteró la carpeta real' }
'OFFLINE_ACL_OK'
POWERSHELL;
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command', str_replace(['__FILE__', '__SCENARIO__'], [$file, $scenario], $script)]);
        $process->mustRun();
        $this->assertStringContainsString('OFFLINE_ACL_OK', $process->getOutput());
    }
}
