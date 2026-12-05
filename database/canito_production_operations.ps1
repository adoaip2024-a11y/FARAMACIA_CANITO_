# Preparation only: dot-sourcing this file performs no database or filesystem changes.
Set-StrictMode -Version Latest

$script:CanitoProductionProject = 'D:\xampp\htdocs\farmacia'
$script:CanitoProductionRoot = 'D:\respaldos_canito\produccion'
$script:CanitoProductionPhp = 'D:\xampp\php\php.exe'

function Get-CanitoProductionTimestamp {
    param([DateTimeOffset]$Value = [DateTimeOffset]::Now)
    $Value.ToString("yyyy-MM-dd'T'HH:mm:ss.ffffffzzz", [Globalization.CultureInfo]::InvariantCulture)
}

function Assert-CanitoProductionBundle {
    $bundleFile = Join-Path $script:CanitoProductionProject 'database\canito_production_bundle.sha256.json'
    $bundle = Get-Content -LiteralPath $bundleFile -Raw -ErrorAction Stop | ConvertFrom-Json
    foreach ($file in $bundle.prepared_files) {
        $absolute = [IO.Path]::GetFullPath($file.Path)
        if (-not $absolute.StartsWith($script:CanitoProductionProject + '\', [StringComparison]::OrdinalIgnoreCase) -or (Get-FileHash -LiteralPath $absolute -Algorithm SHA256).Hash -ine $file.Hash) { throw 'Cambió un auxiliar aprobado.' }
    }
    $protected = Get-Content -LiteralPath (Join-Path $script:CanitoProductionProject 'database\canito_production_protected.sha256.json') -Raw | ConvertFrom-Json
    foreach ($file in $protected) {
        if ((Get-FileHash -LiteralPath $file.Path -Algorithm SHA256).Hash -ine $file.Hash) { throw 'Cambió un archivo protegido.' }
    }
}

function Assert-CanitoNoReparseAncestor {
    param([string]$ExistingPath)
    $entry = Get-Item -LiteralPath $ExistingPath -Force -ErrorAction Stop
    while ($null -ne $entry) {
        if ($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'No se permiten puntos de redirección en las rutas privadas.' }
        $entry = if ($entry -is [IO.FileInfo]) { $entry.Directory } else { $entry.Parent }
    }
}

function Assert-CanitoPrivateFile {
    param([string]$Path)
    Assert-CanitoNoReparseAncestor $Path
    $allowed = @([Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18', 'S-1-5-32-544')
    foreach ($rule in (Get-Acl -LiteralPath $Path).Access) {
        if ($rule.AccessControlType -eq 'Allow' -and $rule.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value -notin $allowed) { throw 'Archivo privado con acceso adicional.' }
    }
}

function Assert-CanitoProductionHost {
    if ($PSVersionTable.PSVersion.Major -lt 7 -or -not $IsWindows) { throw 'Se requiere PowerShell 7 en Windows.' }
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction Stop)
    $processIds = @($listeners.OwningProcess | Sort-Object -Unique)
    if ($processIds.Count -ne 1) { throw 'Identidad ambigua del puerto 3306.' }
    $serverProcess = Get-CimInstance Win32_Process -Filter ('ProcessId = ' + $processIds[0])
    if ($serverProcess.ExecutablePath -ine 'D:\xampp\mysql\bin\mysqld.exe') { throw 'Ejecutable de 3306 inesperado.' }
    [pscustomobject]@{ pid = [int]$processIds[0]; executable = $serverProcess.ExecutablePath }
}

function Assert-CanitoPrivateDirectory {
    param([Parameter(Mandatory)][string]$Path)
    $resolved = [IO.Path]::GetFullPath($Path).TrimEnd('\')
    if ($resolved -ine $script:CanitoProductionRoot -and -not $resolved.StartsWith($script:CanitoProductionRoot + '\', [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Directorio fuera del área privada de producción.'
    }
    $current = Get-Item -LiteralPath $resolved -Force -ErrorAction Stop
    Assert-CanitoNoReparseAncestor $resolved
    while ($null -ne $current -and $current.FullName.Length -ge $script:CanitoProductionRoot.Length) {
        if ($current.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'No se permiten puntos de redirección.' }
        $current = $current.Parent
    }
    $acl = Get-Acl -LiteralPath $resolved
    if (-not $acl.AreAccessRulesProtected) { throw 'El directorio privado todavía hereda permisos.' }
    $allowed = @([Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18', 'S-1-5-32-544')
    foreach ($rule in $acl.Access) {
        $sid = $rule.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value
        if ($rule.AccessControlType -eq 'Allow' -and $sid -notin $allowed) { throw 'ACL privada con otro principal autorizado.' }
    }
}

function Initialize-CanitoProductionEvidenceDirectory {
    # Future authorized operation only. Never changes XAMPP, .env or database accounts.
    param([Parameter(Mandatory)][string]$Path)
    $absolute = [IO.Path]::GetFullPath($Path).TrimEnd('\')
    if ($absolute -ine $script:CanitoProductionRoot -and -not $absolute.StartsWith($script:CanitoProductionRoot + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Ruta privada no autorizada.' }
    if (Test-Path -LiteralPath $absolute) { throw 'No se sobrescribe ni endurece automáticamente un directorio existente.' }
    $parent = Split-Path -Parent $absolute
    Assert-CanitoNoReparseAncestor $parent
    if ($absolute -ine $script:CanitoProductionRoot) { Assert-CanitoPrivateDirectory $parent }
    $null = New-Item -ItemType Directory -Path $absolute -ErrorAction Stop
    $acl = [Security.AccessControl.DirectorySecurity]::new()
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @([Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18', 'S-1-5-32-544')) {
        $rule = [Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new($sid), 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
        $acl.AddAccessRule($rule)
    }
    Set-Acl -LiteralPath $absolute -AclObject $acl -ErrorAction Stop
    Assert-CanitoPrivateDirectory $absolute
}

function Write-CanitoNewFile {
    param([string]$Path, [string]$Content)
    Assert-CanitoPrivateDirectory (Split-Path -Parent $Path)
    $stream = [IO.File]::Open($Path, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
    try {
        $bytes = [Text.UTF8Encoding]::new($false).GetBytes($Content)
        $stream.Write($bytes, 0, $bytes.Length)
    } finally { $stream.Dispose() }
    Assert-CanitoPrivateFile $Path
}

function Invoke-CanitoPrivateProcess {
    param([string]$Executable, [string[]]$Arguments, [AllowEmptyString()][string]$PrivateInput, [string]$OutputFile, [string]$InputFile = '')
    Assert-CanitoPrivateDirectory (Split-Path -Parent $OutputFile)
    if ($Executable -notin @($script:CanitoProductionPhp, 'D:\xampp\mysql\bin\mariadb-dump.exe', 'D:\xampp\mysql\bin\mariadb.exe')) { throw 'Programa no autorizado.' }
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $Executable
    $info.WorkingDirectory = $script:CanitoProductionProject
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardInput = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    $info.StandardInputEncoding = [Text.UTF8Encoding]::new($false)
    $null = $info.Environment.Remove('MYSQL_PWD')
    $info.Environment['CANITO_EXECUTION_MODE'] = 'PRODUCTION'
    foreach ($argument in $Arguments) {
        if ($argument -match '^--password(?:=|$)') { throw 'Contraseña en argumentos prohibida.' }
        $info.ArgumentList.Add($argument)
    }
    $destination = [IO.File]::Open($OutputFile, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
    $process = [Diagnostics.Process]::new()
    $process.StartInfo = $info
    try {
        $null = $process.Start()
        $errors = $process.StandardError.ReadToEndAsync()
        $copy = $process.StandardOutput.BaseStream.CopyToAsync($destination)
        if ($InputFile -ne '') {
            $source = [IO.File]::OpenRead($InputFile)
            try { $source.CopyTo($process.StandardInput.BaseStream) } finally { $source.Dispose() }
        } else { $process.StandardInput.Write($PrivateInput) }
        $process.StandardInput.Close()
        $process.WaitForExit()
        $copy.GetAwaiter().GetResult()
        $diagnostic = $errors.GetAwaiter().GetResult()
        if ($diagnostic.Length -gt 0) {
            $protected = [Security.Cryptography.ProtectedData]::Protect([Text.Encoding]::UTF8.GetBytes($diagnostic), $null, [Security.Cryptography.DataProtectionScope]::CurrentUser)
            Write-CanitoNewFile ($OutputFile + '.stderr.dpapi') ([Convert]::ToBase64String($protected))
        }
        if ($process.ExitCode -ne 0) { throw ('Proceso detenido, código ' + $process.ExitCode + '; diagnóstico DPAPI privado. No reintentar.') }
    } finally {
        $destination.Dispose()
        $process.Dispose()
        $PrivateInput = ''; $diagnostic = $null
    }
}

function Invoke-CanitoProductionPhp {
    param([string[]]$Arguments, [hashtable]$PrivateCredentials, [string]$OutputFile)
    $null = Assert-CanitoProductionHost
    Assert-CanitoProductionBundle
    $phpArguments = @('-d', 'zend.exception_ignore_args=1', '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-d', 'log_errors=0', '-d', 'html_errors=0', 'database/canito_production.php') + $Arguments
    Invoke-CanitoPrivateProcess $script:CanitoProductionPhp $phpArguments ($PrivateCredentials | ConvertTo-Json -Compress) $OutputFile
}

function New-CanitoDumpOptions {
    param([pscredential]$Credential, [int]$Port = 3306)
    if ($Credential.UserName -ne 'root' -or $Port -notin @(3306, 3317)) { throw 'Perfil de respaldo/recuperación no autorizado.' }
    $secret = $Credential.GetNetworkCredential().Password
    if ($secret.IndexOfAny([char[]]"`r`n`0") -ge 0) { throw 'Contraseña no representable en opciones.' }
    $escaped = $secret.Replace('\', '\\').Replace('"', '\"')
    # Exporter profile deliberately excludes local-infile and connect-timeout.
    "[client]`nprotocol=tcp`nhost=127.0.0.1`nport=$Port`nuser=root`npassword=`"$escaped`"`ndefault-character-set=utf8mb4`n"
}

function Get-CanitoProductionDumpArguments {
    param([Parameter(Mandatory)][string]$OptionsFile)
    @("--defaults-file=$OptionsFile", '--single-transaction', '--skip-lock-tables', '--routines', '--triggers', '--events', '--hex-blob', '--complete-insert', '--skip-extended-insert', '--default-character-set=utf8mb4', 'farmacia')
}

function Get-CanitoProductionRecoveryClientArguments {
    param([Parameter(Mandatory)][string]$OptionsFile)
    @("--defaults-file=$OptionsFile", '--protocol=tcp', '--host=127.0.0.1', '--port=3317', '--batch', '--raw', '--skip-column-names', '--local-infile=0', '--connect-timeout=5', '--skip-reconnect', '--abort-source-on-error')
}

function Get-CanitoProductionRestoreCheckArguments {
    param([string]$Database, [string]$BackupSHA256, [string]$SourceSnapshot, [string]$SourceSHA256)
    @("--restore-check=$Database", "--backup-sha256=$BackupSHA256", "--source-snapshot=$SourceSnapshot", "--source-sha256=$SourceSHA256")
}

function Get-CanitoProductionRecoveryFlagSql {
    param([ValidateSet('read_only','skip_grant_tables')][string]$Variable)
    "(CASE BINARY CAST(@@$Variable AS CHAR) WHEN BINARY 'ON' THEN 1 WHEN BINARY '1' THEN 1 WHEN BINARY 'OFF' THEN 0 WHEN BINARY '0' THEN 0 ELSE NULL END)"
}

function Get-CanitoProductionRecoveryIdentityQuery {
    param([Parameter(Mandatory)][string]$Database)
    if ($Database -cnotmatch '^farmacia_recuperacion_\d{8}_\d{6}$') { throw 'Destino de recuperación no autorizado.' }
    $readOnly = Get-CanitoProductionRecoveryFlagSql 'read_only'
    $skipGrants = Get-CanitoProductionRecoveryFlagSql 'skip_grant_tables'
    "SELECT JSON_OBJECT('version',VERSION(),'port',@@port,'server_id',@@server_id,'datadir',@@datadir,'basedir',@@basedir,'plugin_dir',@@plugin_dir,'bind_address',@@bind_address,'pid_file',@@pid_file,'read_only',$readOnly,'skip_grants',$skipGrants,'account',CURRENT_USER(),'exists',(SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME=BINARY '$Database'));"
}

function Assert-CanitoProductionRecoveryFlags {
    param([Parameter(Mandatory)][object]$Identity)
    foreach ($pair in @(@{Name='read_only';Expected=1},@{Name='skip_grants';Expected=0})) {
        $property = $Identity.PSObject.Properties[$pair.Name]
        if ($null -eq $property -or ($property.Value -isnot [int] -and $property.Value -isnot [long]) -or $property.Value -ne $pair.Expected) { throw 'Indicadores de seguridad inesperados; detener.' }
    }
}

function Get-CanitoMaintenancePreflightPhp {
    @'
use App\Support\CanitoProduction;
use App\Support\CanitoProductionObserver;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Application;

$phase = 'BOOTSTRAP';
try {
    require 'D:/xampp/htdocs/farmacia/vendor/autoload.php';
    $app = require 'D:/xampp/htdocs/farmacia/bootstrap/app.php';
    if (! $app instanceof Application || CanitoProduction::path($app->basePath()) !== 'd:/xampp/htdocs/farmacia'
        || CanitoProduction::path(database_path('canito_schema.php')) !== 'd:/xampp/htdocs/farmacia/database/canito_schema.php') {
        throw new RuntimeException('APPLICATION_CONTEXT_REJECTED');
    }
    if (($argv[1] ?? '') === '--offline-context-check') {
        $definition = App\Support\CanitoSchemaAdequacy::definition();
        $history = array_map(static fn (string $migration): array => ['migration' => $migration], $definition['baseline_migrations']);
        CanitoProduction::assertHistory($history, 0);
        if ($app->resolved('db')) {
            throw new RuntimeException('OFFLINE_DATABASE_RESOLVED');
        }
        echo json_encode(['status' => 'OFFLINE_BOOTSTRAP_CONTEXT_OK', 'application' => $app::class, 'history' => count($history), 'database_resolved' => false], JSON_THROW_ON_ERROR);
        exit(0);
    }
    if (isset($argv[1])) {
        throw new RuntimeException('PREFLIGHT_ARGUMENT_REJECTED');
    }
    $phase = 'READ_ONLY_CONNECT';
    $environment = Dotenv\Dotenv::createArrayBacked('D:/xampp/htdocs/farmacia')->load();
    if (($environment['DB_DATABASE'] ?? '') !== 'farmacia' || ($environment['DB_USERNAME'] ?? '') !== 'root'
        || ($environment['DB_CONNECTION'] ?? '') !== 'mysql' || (int) ($environment['DB_PORT'] ?? 3306) !== 3306
        || ($environment['APP_MAINTENANCE_DRIVER'] ?? 'file') !== 'file') {
        throw new RuntimeException('SOURCE_CONFIGURATION_NOT_EXPECTED');
    }
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=farmacia;charset=utf8mb4', 'root', $environment['DB_PASSWORD'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5, PDO::MYSQL_ATTR_LOCAL_INFILE => false]);
    unset($environment);
    $phase = 'WRITERS';
    $observation = (new CanitoProductionObserver($pdo))->inspect();
    foreach ($observation['sessions'] as $session) {
        if ((int) $session['ID'] !== (int) $observation['observer_id']
            && ($session['DB'] === 'farmacia' || in_array($session['USER'], ['root', 'canito_app_farmacia', 'canito_adecuacion'], true))) {
            throw new RuntimeException('ACTIVE_OR_POTENTIAL_SHARED_WRITER');
        }
    }
    $flags = array_column($observation['security_flags'], 'VARIABLE_VALUE', 'VARIABLE_NAME');
    if ($observation['transactions'] !== [] || ! in_array($flags['SKIP_GRANT_TABLES'] ?? null, ['OFF', '0'], true)
        || ($flags['EVENT_SCHEDULER'] ?? '') !== 'OFF' || ! in_array($flags['WSREP_ON'] ?? 'OFF', ['OFF', '0'], true)
        || $observation['replication_channels'] !== [] || $observation['target_objects'] !== []
        || $observation['cross_schema_fks'] !== [] || $observation['external_executable_objects'] !== []) {
        throw new RuntimeException('EXTERNAL_WRITER_OR_DEPENDENCY');
    }
    $grants = array_values(array_filter($observation['schema_grants'], static fn (array $grant): bool => $grant['GRANTEE'] === "'canito_app_farmacia'@'127.0.0.1'"));
    $privileges = array_column($grants, 'PRIVILEGE_TYPE');
    sort($privileges, SORT_STRING);
    if ($privileges !== ['DELETE', 'INSERT', 'SELECT', 'UPDATE']) {
        throw new RuntimeException('APPLICATION_GRANTS_DIFFER');
    }
    foreach ($grants as $grant) {
        if ($grant['TABLE_SCHEMA'] !== 'farmacia' || $grant['IS_GRANTABLE'] !== 'NO') {
            throw new RuntimeException('APPLICATION_GRANT_SCOPE_DIFFERS');
        }
    }
    $phase = 'HISTORY';
    $snapshot = CanitoProduction::snapshot(new MySqlConnection($pdo, 'farmacia', '', ['driver' => 'mysql']));
    CanitoProduction::assertHistory($snapshot['history'], 0);
    if (count($snapshot['tables']) !== 34) {
        throw new RuntimeException('SOURCE_TABLES_DIFFER');
    }
    echo json_encode(['status' => 'PREFLIGHT_READ_ONLY_OK', 'checked_at' => date(DATE_ATOM), 'application' => $app::class, 'observation' => $observation, 'snapshot' => $snapshot, 'application_original_grants' => $grants, 'maintenance_driver' => 'file', 'external_potential_writers' => 0], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
} catch (Throwable $exception) {
    fwrite(STDERR, 'MAINTENANCE_PREFLIGHT_STOPPED phase='.$phase.' class='.$exception::class);
    exit(1);
}
'@
}

function Invoke-CanitoProductionLocalHttpProbe {
    param([ValidateSet('ApachePhp','PhpMyAdminStatic','PhpMyAdminPage')][string]$Target, [ValidateRange(1,45)][int]$TimeoutSeconds = 5)
    $uris = @{ ApachePhp='http://127.0.0.1/index.php'; PhpMyAdminStatic='http://127.0.0.1/phpmyadmin/favicon.ico'; PhpMyAdminPage='http://127.0.0.1/phpmyadmin/' }
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $handler.UseProxy = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $client.Timeout = [Threading.Timeout]::InfiniteTimeSpan
    $cancellation = [Threading.CancellationTokenSource]::new([TimeSpan]::FromSeconds($TimeoutSeconds))
    $watch = [Diagnostics.Stopwatch]::StartNew()
    $response = $null
    try {
        $response = $client.GetAsync($uris[$Target],[Net.Http.HttpCompletionOption]::ResponseHeadersRead,$cancellation.Token).GetAwaiter().GetResult()
        $bodyHash = $null
        if ($Target -ceq 'PhpMyAdminStatic') {
            $bytes = $response.Content.ReadAsByteArrayAsync($cancellation.Token).GetAwaiter().GetResult()
            $bodyHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($bytes)).ToLowerInvariant()
        }
        [pscustomobject]@{ Target=$Target; URI=$uris[$Target]; Outcome='RESPONSE'; StatusCode=[int]$response.StatusCode; Location=[string]$response.Headers.Location; Seconds=$watch.Elapsed.TotalSeconds; BodySHA256=$bodyHash; ErrorClass=$null }
    } catch {
        $exception = $_.Exception.GetBaseException()
        $timeout = $cancellation.IsCancellationRequested -or $exception -is [OperationCanceledException] -or $exception -is [TimeoutException]
        [pscustomobject]@{ Target=$Target; URI=$uris[$Target]; Outcome=if($timeout){'TIMEOUT'}else{'ERROR'}; StatusCode=$null; Location=$null; Seconds=$watch.Elapsed.TotalSeconds; BodySHA256=$null; ErrorClass=$exception.GetType().FullName }
    } finally {
        if ($null -ne $response) { $response.Dispose() }
        $cancellation.Dispose()
        $client.Dispose()
    }
}

function Get-CanitoProductionHttpAvailability {
    param([switch]$IncludePhpMyAdminPage, [scriptblock]$Probe = { param($Target,$Seconds) Invoke-CanitoProductionLocalHttpProbe -Target $Target -TimeoutSeconds $Seconds })
    $php = & $Probe 'ApachePhp' 5
    $static = & $Probe 'PhpMyAdminStatic' 5
    $expectedHash = (Get-FileHash -LiteralPath 'D:\xampp\phpMyAdmin\favicon.ico' -Algorithm SHA256).Hash.ToLowerInvariant()
    $valid = $php.Outcome -ceq 'RESPONSE' -and $php.StatusCode -eq 302 -and $php.Location -ceq 'http://127.0.0.1/dashboard/' -and
        $static.Outcome -ceq 'RESPONSE' -and $static.StatusCode -eq 200 -and $static.BodySHA256 -ceq $expectedHash
    $page = $null
    $warnings = @()
    if ($IncludePhpMyAdminPage) {
        $page = & $Probe 'PhpMyAdminPage' 15
        if ($page.Outcome -cne 'RESPONSE' -or $page.StatusCode -ne 200) { $warnings += 'PHPMYADMIN_FULL_PAGE_DIAGNOSTIC_INCONCLUSIVE' }
    }
    [pscustomobject]@{
        Status=if($valid){'HTTP_SERVICES_AVAILABLE'}else{'HTTP_SERVICES_NOT_VERIFIED'}
        CriticalHttpChecksPassed=[bool]$valid; ApachePhp=$php; PhpMyAdminStatic=$static
        PhpMyAdminPageDiagnostic=$page; DiagnosticWarnings=$warnings
        SQLIdentityAndSelectCheckRequired=$true; WriterIsolationChecksRequired=$true
    }
}

function New-CanitoPhase10HttpTransport {
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $handler.UseProxy = $false
    $handler.UseCookies = $false
    $handler.UseDefaultCredentials = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $client.Timeout = [Threading.Timeout]::InfiniteTimeSpan
    [pscustomobject]@{ Client=$client; Handler=$handler }
}

function Invoke-CanitoPhase10HttpProbe {
    param([ValidateRange(1,45)][int]$TimeoutSeconds = 15)
    $transport = New-CanitoPhase10HttpTransport
    $request = [Net.Http.HttpRequestMessage]::new([Net.Http.HttpMethod]::Get, 'http://127.0.0.1/farmacia/public/login')
    $request.Headers.Host = 'localhost'
    $request.Headers.ConnectionClose = $true
    $identifier = [guid]::NewGuid().ToString('N')
    $request.Headers.UserAgent.ParseAdd('CanitoPhase10Probe/1.0 (' + $identifier + ')')
    $deadline = [Threading.CancellationTokenSource]::new([TimeSpan]::FromSeconds($TimeoutSeconds))
    $watch = [Diagnostics.Stopwatch]::StartNew()
    $phase = 'HEADERS'; $status = $null; $headersMs = $null; $expectedBytes = $null
    $maintenance = ''; $outcome = 'ERROR'; $errorClass = $null
    $response = $null; $stream = $null; $buffer = [byte[]]::new(4096); [long]$received = 0
    try {
        $response = $transport.Client.SendAsync($request, [Net.Http.HttpCompletionOption]::ResponseHeadersRead, $deadline.Token).GetAwaiter().GetResult()
        $headersMs = $watch.ElapsedMilliseconds
        $status = [int]$response.StatusCode
        [Collections.Generic.IEnumerable[string]]$values = $null
        if ($response.Headers.TryGetValues('X-Canito-Maintenance', [ref]$values)) { $maintenance = [string]::Join(',', $values) }
        $expectedBytes = $response.Content.Headers.ContentLength
        $phase = 'BODY'
        if ($null -ne $expectedBytes -and $expectedBytes -gt 65536) { throw [IO.InvalidDataException]::new('Respuesta demasiado grande.') }
        $stream = $response.Content.ReadAsStreamAsync($deadline.Token).GetAwaiter().GetResult()
        while (($length = $stream.ReadAsync($buffer, 0, $buffer.Length, $deadline.Token).GetAwaiter().GetResult()) -gt 0) {
            $received += $length
            if ($received -gt 65536) { throw [IO.InvalidDataException]::new('Respuesta demasiado grande.') }
        }
        if ($null -ne $expectedBytes -and $received -ne $expectedBytes) { throw [IO.InvalidDataException]::new('Respuesta incompleta.') }
        $deadline.Token.ThrowIfCancellationRequested()
        $phase = 'COMPLETE'; $outcome = 'RESPONSE'
    } catch {
        $exception = $_.Exception.GetBaseException()
        $outcome = if ($deadline.IsCancellationRequested -or $exception -is [OperationCanceledException] -or $exception -is [TimeoutException]) { 'TIMEOUT' } else { 'ERROR' }
        $errorClass = $exception.GetType().FullName
    } finally {
        $watch.Stop()
        if ($null -ne $stream) { $stream.Dispose() }
        if ($null -ne $response) { $response.Dispose() }
        [Array]::Clear($buffer, 0, $buffer.Length)
        $request.Dispose(); $deadline.Dispose(); $transport.Client.Dispose()
    }
    [pscustomobject]@{
        RequestId=$identifier; Method='GET'; URI='http://127.0.0.1/farmacia/public/login'; Host='localhost'
        Outcome=$outcome; Phase=$phase; StatusCode=$status; MaintenanceHeader=$maintenance
        HeadersMilliseconds=$headersMs; TotalMilliseconds=$watch.ElapsedMilliseconds
        ContentLengthBytes=$expectedBytes; ReceivedBytes=$received; TimeoutSeconds=$TimeoutSeconds
        ErrorClass=$errorClass; AutomaticRetries=0; Proxy=$false; Redirects=$false
    }
}

function Assert-CanitoPhase10HttpProbe {
    param([Parameter(Mandatory)][object]$Probe, [Parameter(Mandatory)][ValidateSet(200,503)][int]$ExpectedStatus)
    if ($Probe.Outcome -cne 'RESPONSE' -or $Probe.Phase -cne 'COMPLETE' -or $Probe.StatusCode -ne $ExpectedStatus -or
        ($ExpectedStatus -eq 503 -and $Probe.MaintenanceHeader -cne 'farmacia') -or
        ($ExpectedStatus -eq 200 -and -not [string]::IsNullOrEmpty($Probe.MaintenanceHeader))) {
        throw ('HTTP no confirmado: resultado=' + $Probe.Outcome + '; fase=' + $Probe.Phase + '; solicitud=' + $Probe.RequestId)
    }
}

function Get-CanitoPhase10CompletionMessage {
    param([Parameter(Mandatory)][object]$Report)
    if ($Report.status -cne 'PRODUCTION_HTTP_AUTH_AND_MODULES_OK' -or $Report.administrator_id -ne 1 -or
        $Report.current_password_verified -ne $true -or $Report.password_hash_unchanged -ne $true -or
        $Report.http_login -ne 302 -or $Report.http_logout -ne 302 -or $Report.anonymous_dashboard -ne 302 -or
        $Report.csrf_rejected -ne 419 -or $Report.database_account -cne 'canito_app_farmacia@127.0.0.1') {
        throw 'No se muestra una confirmacion exitosa sin evidencia completa.'
    }
    $screens = @('dashboard','catalogo/productos','catalogo/productos/nuevo','compras/proveedores','compras/proveedores/nuevo',
        'compras','compras/nueva','inventario','inventario/movimientos','ventas','ventas/nueva')
    if (@($Report.screens.PSObject.Properties).Count -ne $screens.Count) { throw 'Faltan pantallas verificadas.' }
    foreach ($screen in $screens) {
        $property = $Report.screens.PSObject.Properties[$screen]
        if ($null -eq $property -or $property.Value -ne 200) { throw 'Falta una pantalla verificada.' }
    }
    "Verificacion completada: administrador y 11 pantallas correctos.`n`nAcceso: http://localhost/farmacia/public/login`n`nLa sesion de prueba ya se cerro. No hace falta volver a introducir la contrasena en este auxiliar. Puedes cerrar este aviso."
}

function Show-CanitoPhase10Completion {
    param([Parameter(Mandatory)][object]$Report)
    $message = Get-CanitoPhase10CompletionMessage $Report
    try {
        Add-Type -AssemblyName System.Windows.Forms
        $null = [Windows.Forms.MessageBox]::Show($message, 'Farmacia Canito: verificacion completada', [Windows.Forms.MessageBoxButtons]::OK, [Windows.Forms.MessageBoxIcon]::Information)
    } catch {
        Write-Warning 'Apertura ya verificada; aviso grafico no disponible. Consultar el informe guardado. No repetir autenticacion.'
    }
}

function Get-CanitoTaskActionField {
    param([Parameter(Mandatory)][object]$InputObject, [Parameter(Mandatory)][string]$Name)
    $property = $InputObject.PSObject.Properties[$Name]
    if ($null -ne $property) { return $property.Value }
    return $null
}

function ConvertTo-CanitoTaskActionRecord {
    param([Parameter(Mandatory)][object]$Task, [Parameter(Mandatory)][object]$Action)
    $class = Get-CanitoTaskActionField $Action 'CimClass'
    $type = if ($null -ne $class) { [string](Get-CanitoTaskActionField $class 'CimClassName') } else { 'UNKNOWN' }
    $record = [ordered]@{
        TaskName = [string](Get-CanitoTaskActionField $Task 'TaskName')
        TaskPath = [string](Get-CanitoTaskActionField $Task 'TaskPath')
        State = [string](Get-CanitoTaskActionField $Task 'State')
        ActionType = $type; Execute = $null; Arguments = $null; WorkingDirectory = $null
        ClassId = $null; Data = $null; OtherProperties = @(); Components = @(); ReviewReasons = @()
    }
    switch -CaseSensitive ($type) {
        'MSFT_TaskExecAction' {
            foreach ($name in @('Execute','Arguments','WorkingDirectory')) { $record[$name] = [string](Get-CanitoTaskActionField $Action $name) }
            if ([string]::IsNullOrWhiteSpace($record.Execute)) { $record.ReviewReasons += 'EXECUTABLE_NOT_SPECIFIED' }
        }
        'MSFT_TaskComHandlerAction' {
            $record.ClassId = [string](Get-CanitoTaskActionField $Action 'ClassId')
            $record.Data = [string](Get-CanitoTaskActionField $Action 'Data')
            if ($record.ClassId -cnotmatch '^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$') { $record.ReviewReasons += 'COM_CLASS_ID_INVALID' }
        }
        default {
            $record.OtherProperties = @($Action.PSObject.Properties.Name | Where-Object { $_ -notmatch '^Cim' })
            $record.ReviewReasons += 'UNKNOWN_ACTION_TYPE'
        }
    }
    [pscustomobject]$record
}

function Resolve-CanitoScheduledComAction {
    param([Parameter(Mandatory)][string]$ClassId)
    if ($ClassId -cnotmatch '^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$') { throw 'ClassId no válido.' }
    $components = @()
    foreach ($view in @([Microsoft.Win32.RegistryView]::Registry64,[Microsoft.Win32.RegistryView]::Registry32)) {
        foreach ($hive in @([Microsoft.Win32.RegistryHive]::LocalMachine,[Microsoft.Win32.RegistryHive]::CurrentUser)) {
            $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey($hive,$view)
            try {
                $key = $base.OpenSubKey('SOFTWARE\Classes\CLSID\' + $ClassId)
                if ($null -eq $key) { continue }
                try {
                    foreach ($kind in @('InprocServer32','LocalServer32','TreatAs')) {
                        $server = $key.OpenSubKey($kind)
                        if ($null -eq $server) { continue }
                        try {
                            $value = [string]$server.GetValue('','',[Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
                            if ($value) { $components += [pscustomobject]@{ Hive=[string]$hive; View=[string]$view; Kind=$kind; Command=$value; AppId=$null; Service=$null; ServiceDll=$null } }
                        } finally { $server.Dispose() }
                    }
                    $appId = [string]$key.GetValue('AppID','')
                    if ($appId) {
                        $app = $base.OpenSubKey('SOFTWARE\Classes\AppID\' + $appId)
                        if ($null -eq $app) { continue }
                        try {
                            $serviceName = [string]$app.GetValue('LocalService','')
                            if (-not $serviceName) { continue }
                            if ($serviceName -cnotmatch '^[a-zA-Z0-9_.-]+$') { throw 'Nombre de servicio COM no válido.' }
                            $service = $base.OpenSubKey('SYSTEM\CurrentControlSet\Services\' + $serviceName)
                            if ($null -eq $service) { continue }
                            try {
                                $parameters = $service.OpenSubKey('Parameters')
                                try {
                                    $dll = if ($null -ne $parameters) { [string]$parameters.GetValue('ServiceDll','',[Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames) } else { '' }
                                    $components += [pscustomobject]@{ Hive=[string]$hive; View=[string]$view; Kind='LocalService'; Command=[string]$service.GetValue('ImagePath','',[Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames); AppId=$appId; Service=$serviceName; ServiceDll=$dll }
                                } finally { if ($null -ne $parameters) { $parameters.Dispose() } }
                            } finally { $service.Dispose() }
                        } finally { $app.Dispose() }
                    }
                } finally { $key.Dispose() }
            } finally { $base.Dispose() }
        }
    }
    return $components
}

function Get-CanitoTaskComponentEvidence {
    param([Parameter(Mandatory)][string]$Command)
    $expanded = [Environment]::ExpandEnvironmentVariables($Command).Trim()
    $match = [regex]::Match($expanded,'^(?:"([^"]+\.(?:exe|dll))"|(.+?\.(?:exe|dll)))(?:\s|$)',[Text.RegularExpressions.RegexOptions]::IgnoreCase)
    if (-not $match.Success) { return [pscustomobject]@{Command=$Command;Path=$null;Status='UNRESOLVED_COMMAND';MicrosoftSigned=$false} }
    $path = if ($match.Groups[1].Success) { $match.Groups[1].Value } else { $match.Groups[2].Value }
    if (-not [IO.Path]::IsPathFullyQualified($path) -and [IO.Path]::GetFileName($path) -ceq $path) { $path = Join-Path ([Environment]::GetFolderPath('System')) $path }
    if (-not [IO.Path]::IsPathFullyQualified($path) -or -not (Test-Path -LiteralPath $path -PathType Leaf)) { return [pscustomobject]@{Command=$Command;Path=$path;Status='MISSING_OR_RELATIVE_COMPONENT';MicrosoftSigned=$false} }
    $file = Get-Item -LiteralPath $path -ErrorAction Stop
    $signature = Get-AuthenticodeSignature -LiteralPath $file.FullName -ErrorAction Stop
    $signed = $signature.Status -eq 'Valid' -and $null -ne $signature.SignerCertificate -and $signature.SignerCertificate.Subject -match '(?:O=Microsoft Corporation|CN=Microsoft Windows)'
    [pscustomobject]@{Command=$Command;Path=$file.FullName;Status=[string]$signature.Status;MicrosoftSigned=$signed;Signer=if($null -ne $signature.SignerCertificate){$signature.SignerCertificate.Subject}else{$null};SHA256=(Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash}
}

function Complete-CanitoTaskActionReview {
    param([Parameter(Mandatory)][object]$Record)
    $text = @($Record.TaskName,$Record.TaskPath,$Record.Execute,$Record.Arguments,$Record.WorkingDirectory,$Record.ClassId,$Record.Data) + @($Record.Components | ForEach-Object { Get-CanitoTaskActionField $_ 'Command'; Get-CanitoTaskActionField $_ 'Service'; Get-CanitoTaskActionField $_ 'ServiceDll' })
    if (($text -join "`n") -match 'farmacia|xampp|artisan|(?:mysql|mariadb)(?:\.exe|\s|:)|\.(?:php|sql)(?:\s|$|["''])') { $Record.ReviewReasons += 'POSSIBLE_FARMACIA_WRITER' }
    if ($Record.ActionType -ceq 'MSFT_TaskComHandlerAction') {
        if ($Record.Components.Count -eq 0) { $Record.ReviewReasons += 'COM_COMPONENT_UNRESOLVED' }
        foreach ($component in $Record.Components) {
            if ($component.Hive -ceq 'CurrentUser' -or $component.Kind -ceq 'TreatAs') { $Record.ReviewReasons += 'COM_OVERRIDE_REQUIRES_REVIEW' }
            if (@($component.Evidence).Count -eq 0 -or @($component.Evidence | Where-Object { -not $_.MicrosoftSigned }).Count -ne 0) { $Record.ReviewReasons += 'COM_COMPONENT_NOT_VERIFIED' }
        }
    } elseif ($Record.ActionType -ceq 'MSFT_TaskExecAction') {
        if ($Record.Components.Count -eq 0) { $Record.ReviewReasons += 'EXEC_COMPONENT_UNRESOLVED' }
        foreach ($component in $Record.Components) {
            if (-not $component.MicrosoftSigned) { $Record.ReviewReasons += 'EXEC_COMPONENT_REQUIRES_REVIEW' }
        }
        if (([string]$Record.Execute).Trim('"') -match '(?i)(?:^|[\\/])(?:powershell|pwsh|cmd|wscript|cscript|rundll32|regsvr32|mshta)(?:\.exe)?$') { $Record.ReviewReasons += 'SCRIPT_OR_DISPATCHER_REQUIRES_REVIEW' }
    }
    $Record.ReviewReasons = @($Record.ReviewReasons | Sort-Object -Unique)
    return $Record
}

function Get-CanitoScheduledTaskInventory {
    $records = @()
    $comCache = @{}
    $componentCache = @{}
    foreach ($task in Get-ScheduledTask -ErrorAction Stop) {
        foreach ($action in @($task.Actions)) {
            $record = ConvertTo-CanitoTaskActionRecord $task $action
            if ($record.ActionType -ceq 'MSFT_TaskComHandlerAction' -and $record.ReviewReasons.Count -eq 0) {
                if (-not $comCache.ContainsKey($record.ClassId)) { $comCache[$record.ClassId] = @(Resolve-CanitoScheduledComAction $record.ClassId) }
                $record.Components = @($comCache[$record.ClassId])
                foreach ($component in $record.Components) {
                    $evidence = @()
                    foreach ($command in @($component.Command,$component.ServiceDll) | Where-Object { -not [string]::IsNullOrWhiteSpace($_) }) {
                        if (-not $componentCache.ContainsKey($command)) { $componentCache[$command] = Get-CanitoTaskComponentEvidence $command }
                        $evidence += $componentCache[$command]
                    }
                    $component | Add-Member -NotePropertyName Evidence -NotePropertyValue $evidence -Force
                }
            } elseif ($record.ActionType -ceq 'MSFT_TaskExecAction' -and $record.Execute) {
                if (-not $componentCache.ContainsKey($record.Execute)) { $componentCache[$record.Execute] = Get-CanitoTaskComponentEvidence $record.Execute }
                $record.Components = @($componentCache[$record.Execute])
            }
            $records += Complete-CanitoTaskActionReview $record
        }
    }
    [pscustomobject]@{CheckedAt=(Get-CanitoProductionTimestamp);Actions=$records;RequiresReview=@($records | Where-Object { $_.ReviewReasons.Count -ne 0 });Status=if(@($records | Where-Object { $_.ReviewReasons.Count -ne 0 }).Count){'BLOCKED_REQUIRES_REVIEW'}else{'INVENTORY_VERIFIED'}}
}

function New-CanitoProductionBackup {
    param([ValidateRange(1,12)][int]$Stage, [pscredential]$Administrator, [ValidateSet('Before','After')][string]$Position = 'Before')
    $null = Assert-CanitoProductionHost
    Assert-CanitoPrivateDirectory $script:CanitoProductionRoot
    $prefix = if ($Position -eq 'Before') { 'antes' } else { 'despues' }
    $directory = Join-Path $script:CanitoProductionRoot ('{0}_etapa{1:00}_{2}_{3}' -f $prefix, $Stage, (Get-Date -Format 'yyyyMMdd_HHmmss'), [guid]::NewGuid().ToString('N'))
    Initialize-CanitoProductionEvidenceDirectory $directory
    $private = @{ observer_user = 'root'; observer_password = $Administrator.GetNetworkCredential().Password }
    Invoke-CanitoProductionPhp @('--snapshot') $private (Join-Path $directory 'snapshot.json')
    $snapshot = Get-Content -LiteralPath (Join-Path $directory 'snapshot.json') -Raw | ConvertFrom-Json
    $completed = if ($Position -eq 'Before') { $Stage - 1 } else { $Stage }
    if ($snapshot.history.Count -ne (29 + $completed)) { throw 'El historial no corresponde a la posición del respaldo; no exportar.' }
    $options = Join-Path $directory ('dump_' + [guid]::NewGuid().ToString('N') + '.cnf')
    Write-CanitoNewFile $options (New-CanitoDumpOptions $Administrator)
    $sql = Join-Path $directory 'farmacia.sql'
    try {
        # No --databases: the SQL must remain portable to an independent restoration target.
        $arguments = @(Get-CanitoProductionDumpArguments $options)
        Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb-dump.exe' $arguments '' $sql
    } finally {
        $resolvedOptions = [IO.Path]::GetFullPath($options)
        if ($resolvedOptions.StartsWith($directory + '\', [StringComparison]::OrdinalIgnoreCase) -and (Test-Path -LiteralPath $resolvedOptions)) { Remove-Item -LiteralPath $resolvedOptions -ErrorAction Stop }
    }
    Invoke-CanitoProductionPhp @('--snapshot') $private (Join-Path $directory 'snapshot_after.json')
    $before = Get-Content -LiteralPath (Join-Path $directory 'snapshot.json') -Raw
    $after = Get-Content -LiteralPath (Join-Path $directory 'snapshot_after.json') -Raw
    if ($before -cne $after) { throw 'Cambió farmacia durante la exportación; conservar evidencia, no utilizarla para DDL.' }
    if ((Get-Item -LiteralPath $sql).Length -eq 0 -or -not ((Get-Content -LiteralPath $sql -Tail 5) -match '^-- Dump completed on ')) { throw 'Respaldo incompleto.' }
    $hash = (Get-FileHash -LiteralPath $sql -Algorithm SHA256).Hash.ToLowerInvariant()
    Write-CanitoNewFile ($sql + '.sha256') ($hash + ' *farmacia.sql' + "`n")
    if ((Get-FileHash -LiteralPath $sql -Algorithm SHA256).Hash.ToLowerInvariant() -cne $hash) { throw 'Cambió el SQL exportado.' }
    $manifest = [ordered]@{
        database = 'farmacia'; endpoint = '127.0.0.1:3306'; stage = $Stage; position = $Position
        created_at = (Get-CanitoProductionTimestamp); backup_file = $sql; backup_sha256 = $hash
        bytes = (Get-Item -LiteralPath $sql).Length; tables = @($snapshot.tables.PSObject.Properties).Count
        records = [long](($snapshot.tables.PSObject.Properties.Value | ForEach-Object count) | Measure-Object -Sum).Sum
        migrations = $snapshot.history.Count; constraints = $snapshot.constraints
        snapshot_file = (Join-Path $directory 'snapshot.json')
        snapshot_sha256 = (Get-FileHash -LiteralPath (Join-Path $directory 'snapshot.json') -Algorithm SHA256).Hash.ToLowerInvariant()
        restore_verified = $false
    }
    Write-CanitoNewFile (Join-Path $directory 'respaldo.manifest.json') ($manifest | ConvertTo-Json -Depth 8)
    # Restore verification and evidence finalization are separate, mandatory steps.
    [pscustomobject]@{ Directory = $directory; Backup = $sql; SHA256 = $hash; RestoreVerified = $false }
}

function New-CanitoProductionProof {
    param([ValidateRange(1,12)][int]$Stage, [string]$WriterInventory, [string]$ProtectedManifest, [string]$OutputFile)
    $server = Assert-CanitoProductionHost
    Assert-CanitoPrivateDirectory $script:CanitoProductionRoot
    Assert-CanitoPrivateDirectory (Join-Path $script:CanitoProductionRoot 'secretos')
    $inventory = Get-Content -LiteralPath $WriterInventory -Raw | ConvertFrom-Json
    if ($inventory.writers_stopped -ne $true -or $inventory.recovery_access_verified -ne $true -or $inventory.profile_activated -ne $true) { throw 'Inventario operativo no confirmado.' }
    foreach ($writer in $inventory.stopped_processes) {
        if (Get-Process -Id $writer.pid -ErrorAction SilentlyContinue) { throw 'Un escritor inventariado sigue ejecutándose.' }
    }
    foreach ($port in $inventory.http_ports_must_be_closed) {
        if (($port -isnot [int] -and $port -isnot [long]) -or $port -lt 1 -or $port -gt 65535) { throw 'Puerto de escritor inválido en inventario.' }
        if (Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue) { throw 'Sigue abierto un acceso HTTP de Farmacia que omite Apache.' }
    }
    $response = Invoke-WebRequest -Uri 'http://127.0.0.1/farmacia/public/' -SkipHttpErrorCheck -MaximumRedirection 0
    if ([int]$response.StatusCode -ne 503 -or [string]$response.Headers['X-Canito-Maintenance'] -ne 'farmacia') { throw 'La barrera HTTP de Farmacia no está activa.' }
    $stages = @(Get-ChildItem -LiteralPath (Join-Path $script:CanitoProductionProject 'database\migrations') -Filter '2026_11_09_0434*.php' | Sort-Object Name)
    if ($stages.Count -ne 12) { throw 'Inventario de etapas diferente de doce.' }
    $proof = [ordered]@{ checked_at = (Get-CanitoProductionTimestamp); stage_authorized = $stages[$Stage - 1].BaseName; writers_stopped = $true; recovery_access_verified = $true; profile_activated = $true; http_status = 503; http_marker = 'farmacia'; pid = $server.pid; executable = $server.executable }
    $files = [ordered]@{ bootstrap = (Join-Path $script:CanitoProductionProject 'bootstrap\app.php'); http_gate = (Join-Path $script:CanitoProductionProject 'public\.htaccess'); profile = (Join-Path $script:CanitoProductionRoot 'secretos\aplicacion.json'); protected_manifest = $ProtectedManifest; writer_inventory = $WriterInventory }
    Assert-CanitoPrivateFile $files.profile
    foreach ($kind in $files.Keys) {
        $proof[$kind + '_file'] = $files[$kind]
        $proof[$kind + '_sha256'] = (Get-FileHash -LiteralPath $files[$kind] -Algorithm SHA256).Hash.ToLowerInvariant()
    }
    Write-CanitoNewFile $OutputFile ($proof | ConvertTo-Json -Depth 8)
}

function Invoke-CanitoIndependentRestore {
    # Explicitly limited to a NEW recovery instance, not 3306 or the approved 3316 laboratory.
    param([string]$Backup, [string]$ExpectedSHA256, [string]$SourceSnapshot, [string]$OutputDirectory, [pscredential]$RecoveryAdministrator)
    Assert-CanitoProductionBundle
    . (Join-Path $script:CanitoProductionProject 'database\canito_recovery_preparation.ps1')
    $recoveryServer = Assert-CanitoRecoveryHost
    Assert-CanitoPrivateDirectory $OutputDirectory
    if ($ExpectedSHA256 -cnotmatch '^[a-f0-9]{64}$' -or (Get-FileHash -LiteralPath $Backup -Algorithm SHA256).Hash.ToLowerInvariant() -cne $ExpectedSHA256) { throw 'Respaldo no verificado.' }
    if (Select-String -LiteralPath $Backup -Pattern '^\s*(USE\s|CREATE\s+DATABASE|DROP\s+DATABASE)' -CaseSensitive:$false -Quiet) { throw 'El SQL fija una base; no se importa.' }
    $source = Get-Content -LiteralPath $SourceSnapshot -Raw | ConvertFrom-Json
    $charset = $source.database_defaults.charset
    $collation = $source.database_defaults.collation
    if ($charset -cnotmatch '^[a-z0-9_]+$' -or $collation -cnotmatch '^[a-z0-9_]+$' -or -not $collation.StartsWith($charset + '_', [StringComparison]::Ordinal)) { throw 'Charset/collation de origen no válidos.' }
    $database = 'farmacia_recuperacion_' + (Get-Date -Format 'yyyyMMdd_HHmmss')
    $options = Join-Path $OutputDirectory ('restore_' + [guid]::NewGuid().ToString('N') + '.cnf')
    Write-CanitoNewFile $options (New-CanitoDumpOptions $RecoveryAdministrator 3317)
    try {
        $client = @(Get-CanitoProductionRecoveryClientArguments $options)
        $probe = Join-Path $OutputDirectory 'restore_identity.json'
        $query = Get-CanitoProductionRecoveryIdentityQuery $database
        Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' $client $query $probe
        $identity = Get-Content -LiteralPath $probe -Raw | ConvertFrom-Json
        Assert-CanitoProductionRecoveryFlags $identity
        if ($identity.version -cne '10.11.16-MariaDB' -or $identity.port -ne 3317 -or $identity.server_id -ne 3317 -or $identity.exists -ne 0 -or $identity.datadir.Replace('\','/').TrimEnd('/') -ine 'D:/canito_mariadb_recuperacion/data') { throw 'Instancia de recuperación no preparada o base ya existente.' }
        if ($identity.basedir.Replace('\','/').TrimEnd('/') -ine 'D:/canito_mariadb_recuperacion/runtime' -or $identity.plugin_dir.Replace('\','/').TrimEnd('/') -ine 'D:/canito_mariadb_recuperacion/runtime/lib/plugin' -or $identity.bind_address -cne '127.0.0.1' -or $identity.read_only -ne 1 -or $identity.account -cne 'root@127.0.0.1' -or $identity.pid_file.Replace('\','/') -ine 'D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid' -or [int](Get-Content -LiteralPath $identity.pid_file -Raw) -ne $recoveryServer.PID) { throw 'Identidad, proceso o controles de recuperación diferentes.' }
        Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' $client ("CREATE DATABASE ``$database`` CHARACTER SET $charset COLLATE $collation;") (Join-Path $OutputDirectory 'restore_create.out')
        Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' ($client + @('--database=' + $database)) '' (Join-Path $OutputDirectory 'restore_import.out') $Backup
        $private = @{ restore_port = 3317; restore_user = 'root'; restore_password = $RecoveryAdministrator.GetNetworkCredential().Password }
        $sourceSHA = (Get-FileHash -LiteralPath $SourceSnapshot -Algorithm SHA256).Hash.ToLowerInvariant()
        $verificationArguments = @(Get-CanitoProductionRestoreCheckArguments $database $ExpectedSHA256 $SourceSnapshot $sourceSHA)
        Invoke-CanitoProductionPhp $verificationArguments $private (Join-Path $OutputDirectory 'restauracion.json')
    } finally {
        $absoluteOptions = [IO.Path]::GetFullPath($options)
        $absoluteDirectory = [IO.Path]::GetFullPath($OutputDirectory).TrimEnd('\')
        if ($absoluteOptions.StartsWith($absoluteDirectory + '\', [StringComparison]::OrdinalIgnoreCase) -and (Test-Path -LiteralPath $absoluteOptions)) { Remove-Item -LiteralPath $absoluteOptions -ErrorAction Stop }
    }
    if ((Get-FileHash -LiteralPath $Backup -Algorithm SHA256).Hash.ToLowerInvariant() -cne $ExpectedSHA256) { throw 'El SQL cambió durante la restauración.' }
    [pscustomobject]@{ Database = $database; Port = 3317; Report = (Join-Path $OutputDirectory 'restauracion.json') }
}

function Complete-CanitoProductionBackupEvidence {
    param([string]$Backup, [string]$ExpectedSHA256, [string]$Snapshot, [string]$RestoreReport, [string]$PreflightReport, [string]$Operator, [string]$OutputFile)
    if ([string]::IsNullOrWhiteSpace($Operator) -or (Get-FileHash -LiteralPath $Backup -Algorithm SHA256).Hash.ToLowerInvariant() -cne $ExpectedSHA256) { throw 'Operador o respaldo no válido.' }
    $restore = Get-Content -LiteralPath $RestoreReport -Raw | ConvertFrom-Json
    $preflight = Get-Content -LiteralPath $PreflightReport -Raw | ConvertFrom-Json
    if ($restore.source_snapshot_sha256 -cne (Get-FileHash -LiteralPath $Snapshot -Algorithm SHA256).Hash.ToLowerInvariant()) { throw 'El informe pertenece a otra instantánea.' }
    if ($restore.status -cne 'OK' -or $restore.backup_sha256 -cne $ExpectedSHA256 -or $restore.restored_port -ne 3317 -or $restore.all_columns_equal -ne $true -or $restore.all_structure_equal -ne $true -or $restore.check_table_ok -ne $true -or $preflight.status -cne 'READ_ONLY_CHECK_OK') { throw 'Falta restauración verificada o comprobación física previa.' }
    $evidence = [ordered]@{
        database = 'farmacia'; backup_file = $Backup; backup_sha256 = $ExpectedSHA256
        snapshot_file = $Snapshot; snapshot_sha256 = (Get-FileHash -LiteralPath $Snapshot -Algorithm SHA256).Hash.ToLowerInvariant()
        restore_report_file = $RestoreReport; restore_report_sha256 = (Get-FileHash -LiteralPath $RestoreReport -Algorithm SHA256).Hash.ToLowerInvariant()
        restored_database = $restore.restored_database; restore_verified = $true; writers_stopped = $true
        verified_by = $Operator; verified_at = (Get-CanitoProductionTimestamp); protected_rows_sha256 = $preflight.protected_rows_sha256
    }
    Write-CanitoNewFile $OutputFile ($evidence | ConvertTo-Json -Depth 8)
}
