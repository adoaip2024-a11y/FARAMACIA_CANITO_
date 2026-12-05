<?php

namespace Tests\Feature;

use App\Support\CanitoRehearsal;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CanitoRehearsalOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Las ACL y operaciones de consola requieren Windows.');
        }
    }

    /** @return array<string, mixed> */
    private function purePowerShell(string $script): array
    {
        $file = str_replace("'", "''", database_path('canito_rehearsal_operations.ps1'));
        $process = new Process(['pwsh', '-NoProfile', '-NonInteractive', '-Command',
            '$ErrorActionPreference = "Stop"; . \''.$file.'\'; '.$script], base_path());
        $process->setTimeout(20);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_acl_is_built_in_memory_for_only_the_operator_and_system(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$before=Test-Path -LiteralPath (Get-CanitoSettings).Root
$acl = New-CanitoPrivateAcl
Assert-CanitoPrivateAcl $acl
$rules = @($acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier]))
@{protected=$acl.AreAccessRulesProtected; principals=@($rules | ForEach-Object {$_.IdentityReference.Value}); instance_unchanged=($before -eq (Test-Path -LiteralPath (Get-CanitoSettings).Root))} | ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['protected']);
        $this->assertContains('S-1-5-18', $result['principals']);
        $this->assertTrue($result['instance_unchanged']);
    }

    public function test_broad_ntfs_permissions_are_rejected_without_changing_files(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$acl = New-CanitoPrivateAcl
$acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-1-0'),'Read','Allow'))
$rejected=$false
try {Assert-CanitoPrivateAcl $acl} catch {$rejected=$true}
@{rejected=$rejected} | ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['rejected']);
    }

    public function test_option_file_escapes_quotes_backslashes_and_newlines(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$value='space #"\' + [char]10 + 'tail'
@{escaped=(ConvertTo-CanitoOptionValue $value)} | ConvertTo-Json -Compress
PS);
        $this->assertSame('"space #\\"\\\\\\ntail"', $result['escaped']);
    }

    public function test_bootstrap_contains_only_a_password_verifier_and_never_listens(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$secure=ConvertTo-SecureString 'offline-only' -AsPlainText -Force
$credential=[PSCredential]::new('root',$secure)
$result = & (Get-Module CanitoRehearsalOperations) {
 param($credential)
 $sql=Get-CanitoBootstrapSql $credential
 $verifier=Get-CanitoNativeVerifier $credential
 @{no_plaintext=(!$sql.Contains('offline-only')); hash_valid=($verifier -ceq ('*'+[Convert]::ToHexString([Security.Cryptography.SHA1]::HashData([Security.Cryptography.SHA1]::HashData([Text.Encoding]::UTF8.GetBytes('offline-only')))))); locked=$sql.Contains('"account_locked":true'); local_root=$sql.Contains("'127.0.0.1','root'"); suffix=$sql.EndsWith('-- end.')}
} $credential
$result | ConvertTo-Json -Compress
PS);
        $this->assertNotContains(false, $result);
    }

    public function test_process_arguments_and_child_environment_do_not_contain_the_password(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$env:MYSQL_PWD='synthetic-offline-password'
$env:CANITO_REHEARSAL_PASSWORD='synthetic-offline-password'
$info=New-CanitoProcessInfo 'unused-offline.exe' @('--defaults-file=D:/canito_mariadb_ensayo/secrets/client-example.cnf')
@{arguments=@($info.ArgumentList); mysql_pwd=$info.Environment.ContainsKey('MYSQL_PWD'); canito_pwd=$info.Environment.ContainsKey('CANITO_REHEARSAL_PASSWORD'); encoding=$info.StandardInputEncoding.WebName; parent_unchanged=($env:MYSQL_PWD -eq 'synthetic-offline-password')} | ConvertTo-Json -Compress
PS);
        $this->assertFalse($result['mysql_pwd']);
        $this->assertFalse($result['canito_pwd']);
        $this->assertTrue($result['parent_unchanged']);
        $this->assertSame('utf-8', $result['encoding']);
        $this->assertStringNotContainsString('synthetic-offline-password', implode(' ', $result['arguments']));
    }

    public function test_config_is_validated_without_reading_global_server_options(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$text=[IO.File]::ReadAllText((Get-CanitoSettings).Template)
Assert-CanitoConfigText $text
@{accepted=$true; root=(Get-CanitoSettings).Root; binary=(Get-CanitoSettings).Binary} | ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['accepted']);
        $this->assertSame('D:\\canito_mariadb_ensayo\\runtime\\bin\\mariadbd.exe', $result['binary']);
    }

    #[TestWith(['port=3316', 'port=3306'])]
    #[TestWith(['bind-address=127.0.0.1', 'bind-address=0.0.0.0'])]
    #[TestWith(['named-pipe=OFF', 'named-pipe=ON'])]
    #[TestWith(['basedir=D:/canito_mariadb_ensayo/runtime', 'basedir=D:/xampp/mysql'])]
    public function test_unsafe_server_options_are_rejected(string $before, string $after): void
    {
        $script = '$text=[IO.File]::ReadAllText((Get-CanitoSettings).Template); $text=$text.Replace('.
            "'".$before."','".$after."'); ".
            '$rejected=$false; try {Assert-CanitoConfigText $text} catch {$rejected=$true}; @{rejected=$rejected}|ConvertTo-Json -Compress';
        $this->assertTrue($this->purePowerShell($script)['rejected']);
    }

    public function test_includes_and_duplicate_options_are_rejected(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$text=[IO.File]::ReadAllText((Get-CanitoSettings).Template)
$results=@()
foreach($suffix in @('!include D:/xampp/mysql/bin/my.ini','port=3306')) {
 $rejected=$false
 try {Assert-CanitoConfigText ($text+[char]10+$suffix)} catch {$rejected=$true}
 $results+=$rejected
}
@{results=$results}|ConvertTo-Json -Compress
PS);
        $this->assertSame([true, true], $result['results']);
    }

    public function test_grants_use_the_literal_database_and_only_the_reviewed_metadata_columns(): void
    {
        $sql = file_get_contents(database_path('canito-rehearsal-grants.sql'));
        $this->assertStringContainsString('ON '.chr(96).'farmacia\\_verificacion\\_20261109\\_164129'.chr(96).'.*', $sql);
        $this->assertStringNotContainsString('REFERENCES', $sql);
        $this->assertStringNotContainsString('INDEX', $sql);
        $this->assertStringNotContainsString('GRANT OPTION', $sql);
        foreach (CanitoRehearsal::METADATA_COLUMNS as $table => $columns) {
            $this->assertMatchesRegularExpression('/GRANT SELECT \\(([^)]+)\\) ON mysql\\.'.$table.'\\b/i', $sql);
            preg_match('/GRANT SELECT \\(([^)]+)\\) ON mysql\\.'.$table.'\\b/i', $sql, $matches);
            $actual = array_map(static fn (string $name): string => strtolower(trim($name)), explode(',', $matches[1]));
            $this->assertSame($columns, $actual);
        }
    }

    public function test_secret_builders_are_not_exported_to_the_operator_pipeline(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$names=@(Get-Command -Module CanitoRehearsalOperations | ForEach-Object Name)
@{leaked=@($names | Where-Object {$_ -in @('Get-CanitoClientOptions','Get-CanitoNativeVerifier','Get-CanitoBootstrapSql','Get-CanitoAccountSql','Invoke-CanitoPrivateProcess')})}|ConvertTo-Json -Compress
PS);
        $this->assertSame([], $result['leaked']);
    }

    public function test_all_runtime_files_match_the_reviewed_manifest_without_copying(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$manifest=Get-CanitoRuntimeManifest
$actual=@(Get-CanitoRuntimeInventory 'D:/xampp/mysql')
Assert-CanitoRuntimeEntries $manifest.files $actual
@{count=$actual.Count; configs=@($actual|Where-Object {$_.path -match '\\.(ini|cnf)$'}).Count; bytes=($actual|Measure-Object -Property bytes -Sum).Sum}|ConvertTo-Json -Compress
PS);
        $this->assertSame(134, $result['count']);
        $this->assertSame(0, $result['configs']);
        $this->assertSame(207877117, (int) $result['bytes']);
    }

    #[TestWith(['hash'])]
    #[TestWith(['size'])]
    #[TestWith(['missing'])]
    #[TestWith(['extra'])]
    #[TestWith(['configuration'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['traversal'])]
    public function test_runtime_drift_is_rejected_in_memory(string $problem): void
    {
        $result = $this->purePowerShell('$problem=\''.$problem.'\'; '.<<<'PS'
$manifest=Get-CanitoRuntimeManifest
$actual=@(($manifest.files|ConvertTo-Json -Depth 4)|ConvertFrom-Json)
switch($problem) {
 'hash' {$actual[0].sha256='0'*64}
 'size' {$actual[0].bytes++}
 'missing' {$actual=$actual[1..($actual.Count-1)]}
 'extra' {$actual+=@{path='bin/unreviewed.dll';bytes=1;sha256=('0'*64)}}
 'configuration' {$actual+=@{path='bin/my.INI';bytes=1;sha256=('0'*64)}}
 'duplicate' {$actual+=$actual[0]}
 'traversal' {$actual[0].path='bin/../../mysql/data/file'}
}
$rejected=$false
try {Assert-CanitoRuntimeEntries $manifest.files $actual} catch {$rejected=$true}
@{rejected=$rejected}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['rejected']);
    }

    public function test_php_security_settings_are_per_process_and_contain_no_secrets(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$arguments=@(Get-CanitoPhpArguments check)
$info=New-CanitoProcessInfo (Get-CanitoSettings).Php $arguments
@{arguments=$arguments; phprc=$info.Environment.ContainsKey('PHPRC'); scan=$info.Environment.ContainsKey('PHP_INI_SCAN_DIR'); path=$info.Environment['PATH']}|ConvertTo-Json -Compress
PS);
        foreach (['zend.exception_ignore_args=1', 'display_errors=0', 'display_startup_errors=0', 'log_errors=0', 'html_errors=0',
            'error_log=D:/canito_mariadb_ensayo/logs/php-runner.log'] as $setting) {
            $this->assertContains($setting, $result['arguments']);
        }
        $this->assertFalse($result['phprc']);
        $this->assertFalse($result['scan']);
        $this->assertStringNotContainsString('xampp', $result['path']);
    }

    #[TestWith(['message'])]
    #[TestWith(['password'])]
    #[TestWith(['verifier'])]
    #[TestWith(['temporary'])]
    public function test_unexpected_artisan_output_is_rejected_without_echoing_it(string $kind): void
    {
        $result = $this->purePowerShell('$kind=\''.$kind.'\'; '.<<<'PS'
$bad='{"status":"OK","action":"maintenance","database":"farmacia_verificacion_20261109_164129","port":3316,"'+$kind+'":"SYNTHETIC_SENSITIVE_VALUE"}'
$rejected=$false
$message=''
try {ConvertFrom-CanitoLaravelReport $bad maintenance 1|Out-Null} catch {$rejected=$true; $message=$_.Exception.Message}
@{rejected=$rejected; message=$message}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['rejected']);
        $this->assertStringNotContainsString('SYNTHETIC_SENSITIVE_VALUE', $result['message']);
    }

    public function test_valid_laravel_reports_expose_only_the_fixed_status_and_hashes(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$text=@{status='OK';action='check';database=(Get-CanitoSettings).Database;port=3316;protected_rows_sha256=@{empleado=('0'*64);rol=('1'*64);usuario=('2'*64)}}|ConvertTo-Json -Compress
$report=ConvertFrom-CanitoLaravelReport $text check 1
@{status=$report.status; hashes=$report.protected_rows_sha256.Count}|ConvertTo-Json -Compress
PS);
        $this->assertSame('OK', $result['status']);
        $this->assertSame(3, $result['hashes']);
    }

    private function identityFixture(): string
    {
        return <<<'PS'
$identity=[pscustomobject]@{connection_id=31;port=3316;server_id=3316;datadir='D:/canito_mariadb_ensayo/data/';basedir='D:/canito_mariadb_ensayo/runtime/';plugin_dir='D:/canito_mariadb_ensayo/runtime/lib/plugin/';pid_file='D:/canito_mariadb_ensayo/run/canito.pid';hostname=[Environment]::MachineName;bind='127.0.0.1';account='root@127.0.0.1';version='10.11.16-MariaDB';read_only=1;skip_grants=0};
PS;
    }

    #[TestWith(['port', 3306])]
    #[TestWith(['datadir', 'D:/xampp/mysql/data/'])]
    #[TestWith(['basedir', 'D:/xampp/mysql/'])]
    #[TestWith(['pid_file', 'D:/xampp/mysql/data/mysql.pid'])]
    #[TestWith(['plugin_dir', 'D:/xampp/mysql/lib/plugin/'])]
    #[TestWith(['account', 'root@localhost'])]
    #[TestWith(['connection_id', 0])]
    public function test_shutdown_cannot_accept_the_original_server_or_an_unverified_session(string $field, int|string $value): void
    {
        $result = $this->purePowerShell($this->identityFixture().' $identity.'.$field.'='.json_encode($value).'; '.<<<'PS'
$writer=[IO.StringWriter]::new()
$session=@{identity=$identity;process=[pscustomobject]@{HasExited=$false;StandardInput=$writer}}
$rejected=$false
& (Get-Module CanitoRehearsalOperations) {param($session) try {Send-CanitoShutdown $session} catch {$script:rejected=$true}} $session
@{no_shutdown=($writer.ToString() -eq '')}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['no_shutdown']);
    }

    #[TestWith(['ON', 'OFF', true])]
    #[TestWith([1, 0, true])]
    #[TestWith([true, false, true])]
    #[TestWith(['OFF', 'OFF', false])]
    #[TestWith(['ON', 'ON', false])]
    #[TestWith(['ON ', 'OFF', false])]
    #[TestWith([null, 'OFF', false])]
    #[TestWith(['ON', 'invalid', false])]
    public function test_server_switch_values_keep_security_requirements(mixed $readOnly, mixed $skipGrants, bool $expected): void
    {
        $json = json_encode([$readOnly, $skipGrants], JSON_THROW_ON_ERROR);
        $result = $this->purePowerShell($this->identityFixture().' $values=\''.str_replace("'", "''", $json).'\'|ConvertFrom-Json; '.<<<'PS'
$identity.read_only=$values[0]
$identity.skip_grants=$values[1]
$accepted=$true
try {Assert-CanitoNativeIdentity $identity root} catch {$accepted=$false}
@{accepted=$accepted}|ConvertTo-Json -Compress
PS);
        $this->assertSame($expected, $result['accepted']);
    }

    public function test_shutdown_is_written_to_the_same_verified_session_without_an_admin_process(): void
    {
        $result = $this->purePowerShell($this->identityFixture().' '.<<<'PS'
$writer=[IO.StringWriter]::new()
$reader=[IO.StringReader]::new('{"accepted":true}'+[char]10)
$session=@{identity=$identity;process=[pscustomobject]@{HasExited=$false;StandardInput=$writer;StandardOutput=$reader}}
& (Get-Module CanitoRehearsalOperations) {
 param($session)
 Invoke-CanitoSessionQuery $session "SELECT JSON_OBJECT('accepted',true)"|Out-Null
 Send-CanitoShutdown $session
} $session
@{same_session=($writer.ToString() -match "(?s)^SELECT .*;\r?\nSHUTDOWN;\r?\n$")}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['same_session']);
    }

    private function serverHelpFixture(): string
    {
        return <<<'PS'
$helpText=@'
mariadbd 10.11.16-MariaDB for Win64
Variables (--variable-name=value)
port 3316
server-id 3316
bind-address 127.0.0.1
named-pipe FALSE
skip-networking FALSE
basedir D:/canito_mariadb_ensayo/runtime/
datadir D:/canito_mariadb_ensayo/data/
plugin-dir D:/canito_mariadb_ensayo/runtime/lib/plugin/
pid-file D:/canito_mariadb_ensayo/run/canito.pid
tmpdir D:/canito_mariadb_ensayo/tmp
log-error D:/canito_mariadb_ensayo/logs/canito.err
'@
PS;
    }

    public function test_uninitialized_help_is_checked_without_starting_a_server(): void
    {
        $result = $this->purePowerShell($this->serverHelpFixture()."\n".<<<'PS'
$warning='2026-11-09 23:00:00 0 [Warning] Could not open mysql.plugin table: "Table ''mysql.plugin'' doesn''t exist". Some options may be missing from the help text'
$result=Assert-CanitoServerHelpResult 0 $helpText $warning $true
@{valid=$result.configuration;warning_count=$result.expected_empty_data_warnings;memory=$result.shared_memory_option}|ConvertTo-Json -Compress
PS);
        $this->assertSame('VALID', $result['valid']);
        $this->assertSame(1, $result['warning_count']);
        $this->assertFalse($result['memory']);
    }

    #[TestWith(['exit'])]
    #[TestWith(['diagnostic'])]
    #[TestWith(['nonempty_data_warning'])]
    #[TestWith(['port'])]
    #[TestWith(['bind'])]
    #[TestWith(['path'])]
    #[TestWith(['pipe'])]
    #[TestWith(['network'])]
    #[TestWith(['memory'])]
    #[TestWith(['missing'])]
    public function test_help_errors_and_unsafe_effective_values_are_rejected(string $problem): void
    {
        $result = $this->purePowerShell($this->serverHelpFixture()."\n".'$problem=\''.$problem.'\'; '.<<<'PS'
$diagnostic=''
$exitCode=0
$empty=$true
switch($problem) {
 'exit' {$exitCode=1}
 'diagnostic' {$diagnostic="unknown variable shared-memory=OFF SYNTHETIC_SECRET"}
 'nonempty_data_warning' {$empty=$false;$diagnostic='2026-11-09 23:00:00 0 [Warning] Could not open mysql.plugin table: "Table ''mysql.plugin'' doesn''t exist". Some options may be missing from the help text'}
 'port' {$helpText=$helpText.Replace('port 3316','port 3306')}
 'bind' {$helpText=$helpText.Replace('127.0.0.1','0.0.0.0')}
 'path' {$helpText=$helpText.Replace('D:/canito_mariadb_ensayo/tmp','D:/xampp/tmp')}
 'pipe' {$helpText=$helpText.Replace('named-pipe FALSE','named-pipe TRUE')}
 'network' {$helpText=$helpText.Replace('skip-networking FALSE','skip-networking TRUE')}
 'memory' {$helpText+=[char]10+'  --shared-memory'}
 'missing' {$helpText=$helpText.Replace('Variables (--variable-name=value)','UNRELATED')}
}
$rejected=$false
$safe=$true
try {Assert-CanitoServerHelpResult $exitCode $helpText $diagnostic $empty|Out-Null} catch {$rejected=$true;$safe=!$_.Exception.Message.Contains('SYNTHETIC_SECRET')}
@{rejected=$rejected;safe=$safe}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['rejected']);
        $this->assertTrue($result['safe']);
    }

    #[TestWith(['shared-memory=OFF'])]
    #[TestWith(['shared-memory=ON'])]
    #[TestWith(['shared_memory=OFF'])]
    public function test_unsupported_shared_memory_options_cannot_reappear(string $option): void
    {
        $result = $this->purePowerShell('$option=\''.$option.'\'; '.<<<'PS'
$text=[IO.File]::ReadAllText((Get-CanitoSettings).Template)
$rejected=$false
try {Assert-CanitoConfigText ($text+[char]10+$option)} catch {$rejected=$true}
@{rejected=$rejected}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['rejected']);
    }

    private function emptyResumeFixture(): string
    {
        return <<<'PS'
$state=[pscustomobject]@{root='D:\canito_mariadb_ensayo';data_items=0;secret_items=0;generated_ini=$false;bootstrap_marker=$false;pid_file=$false;lab_processes=0;port_3316_listeners=0;runtime_verified=$true;acl_verified=$true}
PS;
    }

    public function test_an_empty_verified_laboratory_can_be_prepared_for_explicit_resume(): void
    {
        $result = $this->purePowerShell($this->emptyResumeFixture()."\n".<<<'PS'
Assert-CanitoEmptyResumeState $state
@{accepted=$true;explicit_switch=(Get-Command Initialize-CanitoRehearsal).Parameters.ContainsKey('ResumeEmptyLaboratory')}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['accepted']);
        $this->assertTrue($result['explicit_switch']);
    }

    #[TestWith(['data_items'])]
    #[TestWith(['secret_items'])]
    #[TestWith(['generated_ini'])]
    #[TestWith(['bootstrap_marker'])]
    #[TestWith(['pid_file'])]
    #[TestWith(['lab_processes'])]
    #[TestWith(['port_3316_listeners'])]
    #[TestWith(['runtime_verified'])]
    #[TestWith(['acl_verified'])]
    #[TestWith(['root'])]
    #[TestWith(['missing'])]
    public function test_existing_data_credentials_or_processes_prohibit_resume(string $field): void
    {
        $result = $this->purePowerShell($this->emptyResumeFixture()."\n".'$field=\''.$field.'\'; '.<<<'PS'
if($field -eq 'root') {$state.root='D:\xampp\mysql'}
elseif($field -eq 'missing') {$state.PSObject.Properties.Remove('data_items')}
elseif($field -in @('runtime_verified','acl_verified')) {$state.$field=$false}
elseif($state.$field -is [bool]) {$state.$field=$true}
else {$state.$field=1}
$rejected=$false
try {Assert-CanitoEmptyResumeState $state} catch {$rejected=$true}
@{rejected=$rejected}|ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['rejected']);
    }

    #[TestWith(['D:\canito_mariadb_ensayo\runtime/lib/plugin', true])]
    #[TestWith(['d:/CANITO_MARIADB_ENSAYO/runtime/lib/plugin/', true])]
    #[TestWith(['D:/xampp/mysql/lib/plugin', false])]
    #[TestWith(['D:/canito_mariadb_ensayo/runtime/lib/plugin_extra', false])]
    #[TestWith(['runtime/lib/plugin', false])]
    #[TestWith(['D:/canito_mariadb_ensayo/runtime/../runtime/lib/plugin', false])]
    #[TestWith(['\\\\localhost\\D$\\canito_mariadb_ensayo\\runtime\\lib\\plugin', false])]
    public function test_windows_path_equivalence_preserves_the_exact_target(string $actual, bool $expected): void
    {
        $script = '$actual=\''.str_replace("'", "''", $actual).'\'; '.<<<'PS'
$accepted=$true
try {
 & (Get-Module CanitoRehearsalOperations) {
  param($actual)
  Assert-CanitoEquivalentPath $actual 'D:/canito_mariadb_ensayo/runtime/lib/plugin'
 } $actual
} catch {$accepted=$false}
@{accepted=$accepted}|ConvertTo-Json -Compress
PS;
        $this->assertSame($expected, $this->purePowerShell($script)['accepted']);
    }

    public function test_generated_ini_is_checked_and_never_selected_as_normal_server_configuration(): void
    {
        $result = $this->purePowerShell(<<<'PS'
$text=[IO.File]::ReadAllText((Get-CanitoSettings).Template)
$generated=$text+[char]10+(@('[mysqld]','datadir=D:/canito_mariadb_ensayo/data','port=3316','[client]','port=3316') -join [char]10)
Assert-CanitoGeneratedIniText $generated
$rejected=$false
try {Assert-CanitoGeneratedIniText ($generated.Replace('port=3316','port=3306'))} catch {$rejected=$true}
@{accepted=$true; bad_port_rejected=$rejected; final_config=(Get-CanitoSettings).Config} | ConvertTo-Json -Compress
PS);
        $this->assertTrue($result['accepted']);
        $this->assertTrue($result['bad_port_rejected']);
        $this->assertSame('D:/canito_mariadb_ensayo/my.ini', str_replace('\\', '/', $result['final_config']));
    }
}
