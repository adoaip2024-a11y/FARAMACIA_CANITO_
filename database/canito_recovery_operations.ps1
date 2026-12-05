#requires -Version 7.4
param([ValidateSet('Preflight','Initialize','Start','Resume','Verify')][string]$Action, [switch]$LibraryOnly)

$recoveryModule = New-Module -Name CanitoRecoveryOperations -ArgumentList $PSScriptRoot -ScriptBlock {
    param([string]$SourceDirectory)
    $ErrorActionPreference = 'Stop'
    Set-StrictMode -Version Latest
    . (Join-Path $SourceDirectory 'canito_recovery_preparation.ps1')
    $RecoveryRoot = 'D:\canito_mariadb_recuperacion'
    $ProjectRoot = 'D:\xampp\htdocs\farmacia'

    function Assert-RecoveryPath {
        param([string]$Path)
        $absolute = [IO.Path]::GetFullPath($Path)
        if (-not $absolute.Equals($RecoveryRoot,[StringComparison]::OrdinalIgnoreCase) -and -not $absolute.StartsWith($RecoveryRoot + '\',[StringComparison]::OrdinalIgnoreCase)) { throw 'Ruta ajena a recuperación.' }
        $cursor = $absolute
        while ($cursor) {
            if ((Test-Path -LiteralPath $cursor) -and ((Get-Item -LiteralPath $cursor -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'No se permiten enlaces en la ruta.' }
            $cursor = [IO.Path]::GetDirectoryName($cursor)
        }
        return $absolute
    }

    function New-RecoveryAcl {
        param([switch]$Directory)
        $owner = [Security.Principal.WindowsIdentity]::GetCurrent().User
        $acl = if ($Directory) { [Security.AccessControl.DirectorySecurity]::new() } else { [Security.AccessControl.FileSecurity]::new() }
        $inheritance = if ($Directory) { [Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit' } else { [Security.AccessControl.InheritanceFlags]::None }
        $acl.SetOwner($owner)
        $acl.SetAccessRuleProtection($true,$false)
        foreach ($sid in @($owner,[Security.Principal.SecurityIdentifier]::new('S-1-5-18'))) {
            $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($sid,'FullControl',$inheritance,'None','Allow'))
        }
        return $acl
    }

    function Assert-RecoveryAcl {
        param([string]$Path,[switch]$Inherited)
        $null = Assert-RecoveryPath $Path
        $acl = Get-Acl -LiteralPath $Path
        $owner = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
        if ($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne $owner -or (-not $Inherited -and -not $acl.AreAccessRulesProtected)) { throw 'Propietario o herencia de ACL inesperados.' }
        $seen = @()
        foreach ($rule in $acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])) {
            if ($rule.IdentityReference.Value -notin @($owner,'S-1-5-18') -or $rule.AccessControlType -ne 'Allow' -or $rule.FileSystemRights -ne 'FullControl') { throw 'ACL de recuperación demasiado amplia.' }
            $seen += $rule.IdentityReference.Value
        }
        if (@($seen | Sort-Object -Unique).Count -ne 2) { throw 'ACL privada incompleta.' }
    }

    function New-RecoveryDirectory {
        param([string]$Path)
        $absolute = Assert-RecoveryPath $Path
        if (Test-Path -LiteralPath $absolute) { throw 'No se reutilizan directorios automáticamente.' }
        $null = [IO.FileSystemAclExtensions]::Create([IO.DirectoryInfo]::new($absolute),(New-RecoveryAcl -Directory))
        Assert-RecoveryAcl $absolute
    }

    function Write-RecoveryFile {
        param([string]$Path,[string]$Content)
        $absolute = Assert-RecoveryPath $Path
        Assert-RecoveryAcl ([IO.Path]::GetDirectoryName($absolute))
        $stream = [IO.FileSystemAclExtensions]::Create([IO.FileInfo]::new($absolute),[IO.FileMode]::CreateNew,[Security.AccessControl.FileSystemRights]::Write,[IO.FileShare]::None,4096,[IO.FileOptions]::WriteThrough,(New-RecoveryAcl))
        try { $bytes = [Text.UTF8Encoding]::new($false).GetBytes($Content); $stream.Write($bytes,0,$bytes.Length) } finally { $stream.Dispose() }
        Assert-RecoveryAcl $absolute
    }

    function Save-RecoveryDiagnostic {
        param([string]$Name,[string]$Content)
        $bytes = [Text.Encoding]::UTF8.GetBytes($Content)
        try {
            $encrypted = [Security.Cryptography.ProtectedData]::Protect($bytes,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)
            Write-RecoveryFile (Join-Path $RecoveryRoot ('logs/' + $Name + '.dpapi')) ([Convert]::ToBase64String($encrypted))
        } finally { [Array]::Clear($bytes,0,$bytes.Length) }
    }

    function Assert-RecoveryProtectedFiles {
        $bundle = Get-Content -LiteralPath (Join-Path $SourceDirectory 'canito_production_bundle.sha256.json') -Raw | ConvertFrom-Json
        $protected = Get-Content -LiteralPath (Join-Path $SourceDirectory 'canito_production_protected.sha256.json') -Raw | ConvertFrom-Json
        foreach ($file in @($bundle.prepared_files) + @($protected)) {
            if ((Get-FileHash -LiteralPath $file.Path -Algorithm SHA256).Hash -ine $file.Hash) { throw 'Cambió un archivo protegido o aprobado.' }
        }
    }

    function New-RecoveryProcessInfo {
        param([string]$Executable,[string[]]$Arguments)
        $Executable = [IO.Path]::GetFullPath($Executable)
        if ($Executable -ine 'D:\xampp\php\php.exe') { $null = Assert-RecoveryPath $Executable }
        if ($Executable -inotmatch '\\(?:php|mariadbd)\.exe$') { throw 'Ejecutable no autorizado.' }
        foreach ($argument in $Arguments) {
            if ($argument -match '^--(?:password|service|install|install-manual|remove)(?:=|$)' -or $argument -match '^--port=3306$') { throw 'Argumento administrativo no autorizado.' }
        }
        $info = [Diagnostics.ProcessStartInfo]::new()
        $info.FileName = $Executable
        $info.UseShellExecute = $false
        $info.CreateNoWindow = $true
        $info.WorkingDirectory = if (Test-Path -LiteralPath $RecoveryRoot) { $RecoveryRoot } else { $ProjectRoot }
        $info.RedirectStandardInput = $true; $info.RedirectStandardOutput = $true; $info.RedirectStandardError = $true
        $info.StandardInputEncoding = [Text.UTF8Encoding]::new($false)
        foreach ($argument in $Arguments) { $info.ArgumentList.Add($argument) }
        if ($Executable -ieq 'D:\xampp\php\php.exe') {
            $expectedArguments = @(Get-RecoveryIdentityArguments)
            if ($Arguments.Count -ne $expectedArguments.Count) { throw 'Solo se permite el verificador SQL aislado de recuperación.' }
            for ($index = 0; $index -lt $Arguments.Count; $index++) {
                if ($Arguments[$index] -cne $expectedArguments[$index]) { throw 'Código PHP o argumentos fuera del verificador SQL autorizado para 3317.' }
            }
        }
        foreach ($key in @('MYSQL_PWD','MYSQL_HOME','MYSQL_GROUP_SUFFIX','MARIADB_GROUP_SUFFIX','MYSQL_TEST_LOGIN_FILE','MARIADB_NEW_DIRECTORY_SDDL','PHPRC','PHP_INI_SCAN_DIR')) { $null = $info.Environment.Remove($key) }
        $info.Environment['PATH'] = $RecoveryRoot + '\runtime\bin;' + [Environment]::GetFolderPath('System') + ';' + $env:WINDIR
        return $info
    }

    function Invoke-RecoveryNative {
        param([string]$Name,[string]$Executable,[string[]]$Arguments,[string]$PrivateInput = '',[int]$Timeout = 30000,[switch]$AllowDiagnostic)
        $process = [Diagnostics.Process]::new()
        $process.StartInfo = New-RecoveryProcessInfo $Executable $Arguments
        try {
            $null = $process.Start()
            $outTask = $process.StandardOutput.ReadToEndAsync(); $errTask = $process.StandardError.ReadToEndAsync()
            $process.StandardInput.Write($PrivateInput); $process.StandardInput.Close()
            if (-not $process.WaitForExit($Timeout)) { throw ('Tiempo agotado en PID ' + $process.Id + '; no se terminará ni reintentará.') }
            $output = $outTask.GetAwaiter().GetResult(); $diagnostic = $errTask.GetAwaiter().GetResult()
            if (Test-Path -LiteralPath (Join-Path $RecoveryRoot 'logs')) {
                Save-RecoveryDiagnostic ($Name + '.stdout') $output
                Save-RecoveryDiagnostic ($Name + '.stderr') $diagnostic
            }
            $errorText = if ($Name -eq 'configuration_help') { $diagnostic } else { $output + "`n" + $diagnostic }
            if ($process.ExitCode -ne 0 -or $errorText -match '(?im)\[ERROR\]|\bERROR\s+\d{3,5}\b|FATAL ERROR' -or (-not $AllowDiagnostic -and $diagnostic.Trim())) { throw ('Proceso ' + $Name + ' detenido, código ' + $process.ExitCode + '; evidencia privada conservada.') }
            return [pscustomobject]@{ Output=$output; Diagnostic=$diagnostic; ExitCode=$process.ExitCode }
        } finally { $PrivateInput = ''; $process.Dispose() }
    }

    function Read-RecoveryOriginalIdentity {
        $listeners = @(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction Stop)
        $ids = @($listeners.OwningProcess | Sort-Object -Unique)
        if ($ids.Count -ne 1 -or [int]$ids[0] -le 0) { throw 'PID de 3306 ausente o ambiguo.' }
        $native = Get-CimInstance Win32_Process -Filter ('ProcessId = ' + $ids[0]) -ErrorAction Stop
        if ($native.ExecutablePath -ine 'D:\xampp\mysql\bin\mysqld.exe') { throw 'Ejecutable original inesperado.' }
        $pidFile = 'D:/xampp/mysql/data/mysql.pid'
        if ([int](Get-Content -LiteralPath $pidFile -Raw -ErrorAction Stop) -ne [int]$ids[0]) { throw 'El PID local de XAMPP no coincide con su proceso.' }
        $services = @(Get-CimInstance Win32_Service -Filter ('ProcessId = ' + $ids[0]) -ErrorAction Stop |
            Sort-Object Name | Select-Object Name,State,StartMode,ProcessId,PathName)
        [pscustomobject]@{
            Source='WINDOWS_ONLY'; PID=[int]$ids[0]; Executable=$native.ExecutablePath
            Created=$native.CreationDate.ToString('yyyy-MM-ddTHH:mm:ss.ffffffK'); PIDFile=$pidFile
            Listeners=@($listeners | Sort-Object LocalAddress,LocalPort | Select-Object LocalAddress,LocalPort,OwningProcess)
            Services=$services
        }
    }

    function Assert-RecoveryOriginalProcessUnchanged {
        param([Parameter(Mandatory)][object]$Before,[Parameter(Mandatory)][object]$After)
        foreach ($snapshot in @($Before,$After)) {
            if ($snapshot.Source -cne 'WINDOWS_ONLY' -or [int]$snapshot.PID -le 0 -or
                $snapshot.Executable -ine 'D:\xampp\mysql\bin\mysqld.exe' -or
                $snapshot.PIDFile -cne 'D:/xampp/mysql/data/mysql.pid' -or
                [string]::IsNullOrWhiteSpace($snapshot.Created)) { throw 'Identidad local de XAMPP inválida.' }
        }
        foreach ($field in @('Source','PID','Executable','Created','PIDFile','Listeners','Services')) {
            if (($Before.$field | ConvertTo-Json -Depth 6 -Compress) -cne ($After.$field | ConvertTo-Json -Depth 6 -Compress)) {
                throw 'Cambió el proceso, escucha o servicio de XAMPP durante el arranque de recuperación.'
            }
        }
    }

    function Test-RecoveryPreflight {
        if (-not $IsWindows -or $PSVersionTable.PSVersion -lt [version]'7.4') { throw 'Se requiere PowerShell 7.4+ en Windows.' }
        Assert-RecoveryProtectedFiles
        if (Test-Path -LiteralPath $RecoveryRoot) { throw 'La carpeta de recuperación ya existe; no se reanuda automáticamente.' }
        if (Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ 3317) { throw '3317 está ocupado.' }
        $drive = [IO.DriveInfo]::new('D:\')
        if ($drive.DriveFormat -ne 'NTFS' -or $drive.AvailableFreeSpace -lt 2GB) { throw 'NTFS o espacio insuficientes.' }
        Assert-CanitoRecoveryConfigurationText ([IO.File]::ReadAllText((Get-CanitoRecoverySettings).Template))
        $runtime = Test-CanitoRecoveryRuntimeSource
        $original = Read-RecoveryOriginalIdentity
        [pscustomobject]@{ Status='PREFLIGHT_OK'; Port3317Free=$true; RuntimeFiles=$runtime.Files; Original=$original; FreeBytes=$drive.AvailableFreeSpace }
    }

    function Set-RecoveryTreeAcl {
        $items = @((Get-Item -LiteralPath $RecoveryRoot -Force)) + @(Get-ChildItem -LiteralPath $RecoveryRoot -Recurse -Force)
        foreach ($item in $items) {
            $null = Assert-RecoveryPath $item.FullName
            if ($item.PSIsContainer) { [IO.FileSystemAclExtensions]::SetAccessControl([IO.DirectoryInfo]::new($item.FullName),(New-RecoveryAcl -Directory)) }
            else { [IO.FileSystemAclExtensions]::SetAccessControl([IO.FileInfo]::new($item.FullName),(New-RecoveryAcl)) }
        }
        Assert-RecoveryTreeAcl
    }

    function Assert-RecoveryTreeAcl {
        Assert-RecoveryAcl $RecoveryRoot
        foreach ($item in Get-ChildItem -LiteralPath $RecoveryRoot -Recurse -Force) { Assert-RecoveryAcl $item.FullName -Inherited }
    }

    function Assert-RecoveryRuntime {
        $manifest = Get-Content -LiteralPath (Join-Path $SourceDirectory 'canito-rehearsal-runtime.sha256.json') -Raw | ConvertFrom-Json
        $files = @(Get-ChildItem -LiteralPath (Join-Path $RecoveryRoot 'runtime') -Recurse -File -Force)
        if ($files.Count -ne 134) { throw 'La copia no contiene exactamente 134 archivos.' }
        foreach ($entry in $manifest.files) {
            $path = Assert-RecoveryPath (Join-Path $RecoveryRoot ('runtime/' + $entry.path))
            if ((Get-Item -LiteralPath $path).Length -ne $entry.bytes -or (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash -ine $entry.sha256) { throw 'SHA-256 o tamaño del runtime incorrectos.' }
        }
        foreach ($item in $files) { if ($item.Extension -iin @('.ini','.cnf')) { throw 'Configuración ajena dentro del runtime.' } }
    }

    function New-RecoveryCredential {
        $password = [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(48))
        $payload = @{username='root';password=$password;host='127.0.0.1';port=3317} | ConvertTo-Json -Compress
        $bytes = [Text.Encoding]::UTF8.GetBytes($payload)
        try {
            $blob = [Security.Cryptography.ProtectedData]::Protect($bytes,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)
            $file = Join-Path $RecoveryRoot 'secrets/root.dpapi'
            Write-RecoveryFile $file ([Convert]::ToBase64String($blob))
            $roundtrip = Read-RecoveryCredential
            if ($roundtrip.password -cne $password -or $roundtrip.username -cne 'root') { throw 'DPAPI no conserva la credencial.' }
        } finally { $password=$null; $payload=$null; [Array]::Clear($bytes,0,$bytes.Length) }
    }

    function Read-RecoveryCredential {
        $file = Join-Path $RecoveryRoot 'secrets/root.dpapi'
        Assert-RecoveryAcl $file
        $blob = [Convert]::FromBase64String([IO.File]::ReadAllText($file))
        $bytes = [Security.Cryptography.ProtectedData]::Unprotect($blob,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)
        try { return ([Text.Encoding]::UTF8.GetString($bytes) | ConvertFrom-Json) } finally { [Array]::Clear($bytes,0,$bytes.Length) }
    }

    function Get-RecoverySystemScripts {
        return @('mysql_system_tables.sql','mysql_system_tables_data.sql','fill_help_tables.sql','mysql_performance_tables.sql','mysql_sys_schema.sql')
    }

    function Get-RecoveryCredentialSql {
        param([string]$Password)
        if ($Password.Length -lt 32) { throw 'Credencial nueva insuficiente.' }
        $first = [Security.Cryptography.SHA1]::HashData([Text.Encoding]::UTF8.GetBytes($Password))
        $verifier = '*' + [Convert]::ToHexString([Security.Cryptography.SHA1]::HashData($first))
        $patch = @{version_id=101116;access=[long]549755813887;plugin='mysql_native_password';authentication_string=$verifier;account_locked=$false} | ConvertTo-Json -Compress
        return "DELIMITER ;`nUSE mysql;`nUPDATE global_priv SET Priv=JSON_MERGE_PATCH(Priv,'{`"account_locked`":true}');`nINSERT INTO global_priv(Host,User,Priv) VALUES('127.0.0.1','root','$patch') ON DUPLICATE KEY UPDATE Priv=JSON_MERGE_PATCH(JSON_REMOVE(Priv,'$.auth_or'),'$patch');`n-- end"
    }

    function Get-RecoveryBootstrapSql {
        $builder = [Text.StringBuilder]::new()
        $null = $builder.Append("CREATE DATABASE mysql;`nUSE mysql;`n")
        foreach ($file in Get-RecoverySystemScripts) {
            $path = Join-Path $RecoveryRoot ('runtime/share/' + $file)
            $null = $builder.Append([IO.File]::ReadAllText($path)).Append("`n")
        }
        $credential = Read-RecoveryCredential
        $null = $builder.Append((Get-RecoveryCredentialSql $credential.password))
        $credential = $null
        return $builder.ToString()
    }

    function Assert-RecoveryHelp {
        param([string]$Output,[string]$Diagnostic)
        if ($Output -notmatch '10\.11\.16-MariaDB') { throw 'Versión nativa diferente.' }
        foreach ($line in ($Diagnostic -split '\r?\n')) {
            if ($line.Trim() -and $line -notmatch '\[Warning\] Could not open mysql\.plugin table:.*doesn.t exist.*Some options may be missing') { throw 'Diagnóstico de configuración no aprobado.' }
        }
        $values = @{}
        $header = [regex]::Match($Output,'(?m)^Variables\s')
        if (-not $header.Success) { throw 'Falta configuración efectiva en ayuda.' }
        foreach ($match in [regex]::Matches($Output.Substring($header.Index),'(?m)^([a-z][a-z0-9_-]*)[ \t]+([^\r\n]*)$')) { $values[$match.Groups[1].Value.Replace('_','-')]=$match.Groups[2].Value.Trim() }
        foreach ($entry in @{'port'='3317';'server-id'='3317';'bind-address'='127.0.0.1'}.GetEnumerator()) {
            if ($values[$entry.Key] -cne $entry.Value) { throw 'Puerto, identidad o bind efectivos incorrectos.' }
        }
        foreach ($entry in @{'basedir'='runtime';'datadir'='data';'plugin-dir'='runtime/lib/plugin';'tmpdir'='tmp';'pid-file'='run/canito-recuperacion.pid';'log-error'='logs/canito-recuperacion.err'}.GetEnumerator()) {
            if ($values[$entry.Key].Replace('\','/').TrimEnd('/') -ine ($RecoveryRoot.Replace('\','/') + '/' + $entry.Value)) { throw 'Ruta efectiva ajena a recuperación.' }
        }
        foreach ($key in @('named-pipe','skip-networking')) { if ($values[$key] -notin @('FALSE','OFF','0')) { throw 'Protocolo de escucha no aprobado.' } }
    }

    function Initialize-RecoveryInstance {
        $preflight = Test-RecoveryPreflight
        New-RecoveryDirectory $RecoveryRoot
        foreach ($relative in @('runtime','runtime/bin','runtime/share','runtime/lib','runtime/lib/plugin','data','run','logs','tmp','secrets')) { New-RecoveryDirectory (Join-Path $RecoveryRoot $relative) }
        Write-RecoveryFile (Join-Path $RecoveryRoot 'run/original-before.json') ($preflight.Original | ConvertTo-Json -Depth 8)
        $manifestFile = Join-Path $SourceDirectory 'canito-rehearsal-runtime.sha256.json'
        $manifest = Get-Content -LiteralPath $manifestFile -Raw | ConvertFrom-Json
        foreach ($entry in $manifest.files) {
            $target = Assert-RecoveryPath (Join-Path $RecoveryRoot ('runtime/' + $entry.path))
            $parents = [Collections.Generic.Stack[string]]::new(); $parent = [IO.Path]::GetDirectoryName($target)
            while (-not (Test-Path -LiteralPath $parent)) { $parents.Push($parent); $parent=[IO.Path]::GetDirectoryName($parent) }
            while ($parents.Count) { New-RecoveryDirectory $parents.Pop() }
            Copy-Item -LiteralPath (Join-Path $manifest.source $entry.path) -Destination $target -ErrorAction Stop
        }
        Write-RecoveryFile (Join-Path $RecoveryRoot 'runtime-manifest.json') ([IO.File]::ReadAllText($manifestFile))
        Write-RecoveryFile (Join-Path $RecoveryRoot 'canito-recovery.ini') ([IO.File]::ReadAllText((Get-CanitoRecoverySettings).Template))
        Set-RecoveryTreeAcl
        Assert-RecoveryRuntime
        New-RecoveryCredential
        $binary = Join-Path $RecoveryRoot 'runtime/bin/mariadbd.exe'
        $configArgument = '--defaults-file=' + (Join-Path $RecoveryRoot 'canito-recovery.ini')
        $help = Invoke-RecoveryNative 'configuration_help' $binary @($configArgument,'--verbose','--help') -AllowDiagnostic
        Assert-RecoveryHelp $help.Output $help.Diagnostic
        if (@(Get-ChildItem -LiteralPath (Join-Path $RecoveryRoot 'data') -Force).Count -ne 0) { throw 'La validación dejó datos inesperados antes de inicializar.' }
        $sql = Get-RecoveryBootstrapSql
        $null = Invoke-RecoveryNative 'system_bootstrap' $binary @($configArgument,'--bootstrap','--skip-networking','--skip-log-bin','--console') $sql -Timeout 120000 -AllowDiagnostic
        $sql = $null
        Set-RecoveryTreeAcl
        Assert-RecoveryRuntime
        if (Test-Path -LiteralPath (Join-Path $RecoveryRoot 'data/test')) { throw 'Se creó una base no autorizada.' }
        if (Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ 3317) { throw 'La inicialización abrió un puerto inesperadamente.' }
        $after = Read-RecoveryOriginalIdentity
        if (($after | ConvertTo-Json -Depth 8 -Compress) -cne ($preflight.Original | ConvertTo-Json -Depth 8 -Compress)) { throw 'Cambió la identidad original.' }
        Assert-RecoveryProtectedFiles
        $report = [ordered]@{ Status='INITIALIZED_NO_LISTENER'; Root=$RecoveryRoot; RuntimeFiles=134; Credentials='DPAPI CurrentUser'; ACL='OWNER_AND_SYSTEM'; SystemScripts=(Get-RecoverySystemScripts); TestDatabaseCreated=$false; WindowsServiceCreated=$false; Original=$after; VerifiedAt=(Get-Date).ToString('o') }
        Write-RecoveryFile (Join-Path $RecoveryRoot 'run/initialized.json') ($report | ConvertTo-Json -Depth 8)
        return $report
    }

    function Get-RecoverySwitchNormalizerPhp {
        @'
$normalizeSwitch = static function (mixed $value): int {
    return match ($value) {
        1, '1', 'ON' => 1,
        0, '0', 'OFF' => 0,
        default => throw new RuntimeException('Indicador MariaDB no admitido.'),
    };
};
'@
    }

    function Get-RecoverySqlTarget {
        [pscustomobject]@{ Host='127.0.0.1'; Port=3317; Database='farmacia_recuperacion_20261127_003811'; Username='root' }
    }

    function Assert-RecoverySqlTarget {
        param([string]$HostName,[int]$Port,[string]$Database,[string]$Username)
        if ($Port -eq 3306) { throw 'Conexiones SQL a producción 3306 expresamente prohibidas.' }
        $target = Get-RecoverySqlTarget
        if ($HostName -cne $target.Host -or $Port -ne $target.Port -or $Database -cne $target.Database -or $Username -cne $target.Username) {
            throw 'Destino SQL diferente de la base de recuperación autorizada en 127.0.0.1:3317.'
        }
    }

    function Get-RecoverySqlPolicyPhp {
        @'
$recoveryDsn = static function (array $target): string {
    if (($target['port'] ?? null) === 3306) {
        throw new RuntimeException('Conexiones SQL a producción 3306 expresamente prohibidas.');
    }
    if (($target['host'] ?? null) !== '127.0.0.1' || ($target['port'] ?? null) !== 3317
        || ($target['database'] ?? null) !== 'farmacia_recuperacion_20261127_003811'
        || ($target['username'] ?? null) !== 'root'
        || ! is_string($target['password'] ?? null) || $target['password'] === '') {
        throw new RuntimeException('Destino o credencial fuera de la recuperación autorizada.');
    }
    return 'mysql:host=127.0.0.1;port=3317;dbname=farmacia_recuperacion_20261127_003811;charset=utf8mb4';
};
'@
    }

    function Get-RecoveryIdentityPhp {
        (Get-RecoverySwitchNormalizerPhp) + "`n" + (Get-RecoverySqlPolicyPhp) + "`n" + @'
try {
 $c=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
 $p=new PDO($recoveryDsn($c),$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5,PDO::MYSQL_ATTR_LOCAL_INFILE=>false]);unset($c);
 $r=$p->query('SELECT VERSION() AS version,@@port AS port,@@server_id AS server_id,@@datadir AS datadir,@@basedir AS basedir,@@plugin_dir AS plugin_dir,@@pid_file AS pid_file,@@bind_address AS bind_address,@@read_only AS read_only,@@skip_grant_tables AS skip_grants,CURRENT_USER() AS account,DATABASE() AS db')->fetch(PDO::FETCH_ASSOC);
 $r['read_only']=$normalizeSwitch($r['read_only']);$r['skip_grants']=$normalizeSwitch($r['skip_grants']);
 $norm=static fn($v)=>strtolower(rtrim(str_replace(chr(92),'/',$v),'/'));
 if($r['version']!=='10.11.16-MariaDB'||(int)$r['port']!==3317||(int)$r['server_id']!==3317||(int)$r['read_only']!==1||(int)$r['skip_grants']!==0||$r['account']!=='root@127.0.0.1'||$r['bind_address']!=='127.0.0.1'||$r['db']!=='farmacia_recuperacion_20261127_003811'||$norm($r['datadir'])!=='d:/canito_mariadb_recuperacion/data'||$norm($r['basedir'])!=='d:/canito_mariadb_recuperacion/runtime'||$norm($r['plugin_dir'])!=='d:/canito_mariadb_recuperacion/runtime/lib/plugin'||$norm($r['pid_file'])!=='d:/canito_mariadb_recuperacion/run/canito-recuperacion.pid'){throw new RuntimeException();}
 $r['schemas']=$p->query('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME')->fetchAll(PDO::FETCH_COLUMN);
 $r['accounts']=$p->query("SELECT User,Host,COALESCE(JSON_VALUE(Priv,'$.account_locked'),'false') AS locked FROM mysql.global_priv ORDER BY User,Host")->fetchAll(PDO::FETCH_ASSOC);
 foreach($r['accounts'] as $a){if($a['User']==='root'&&$a['Host']==='127.0.0.1'){if(in_array($a['locked'],['true','1'],true)){throw new RuntimeException();}}elseif(!in_array($a['locked'],['true','1'],true)){throw new RuntimeException();}}
 $r['system_tables']=(int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='mysql'")->fetchColumn();
 if($r['system_tables']<20){throw new RuntimeException();}
 echo json_encode($r,JSON_THROW_ON_ERROR);
}catch(Throwable){fwrite(STDERR,'RECOVERY_IDENTITY_OR_SECURITY_FAILED');exit(1);}
'@
    }

    function Get-RecoveryIdentityArguments {
        @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0','-d','log_errors=0','-d','html_errors=0','-r',(Get-RecoveryIdentityPhp))
    }

    function Read-RecoveryIdentity {
        param([string[]]$ExpectedRecoveryDatabases = @())
        $target = Get-RecoverySqlTarget
        $credential = Read-RecoveryCredential
        Assert-RecoverySqlTarget $credential.host $credential.port $target.Database $credential.username
        $payload = [ordered]@{host=$target.Host;port=$target.Port;database=$target.Database;username=$credential.username;password=$credential.password}
        $result = Invoke-RecoveryNative ('identity_' + [guid]::NewGuid().ToString('N')) 'D:\xampp\php\php.exe' @(Get-RecoveryIdentityArguments) ($payload | ConvertTo-Json -Compress)
        $credential = $null; $payload = $null
        $identity = $result.Output | ConvertFrom-Json
        Assert-CanitoRecoverySchemas $identity.schemas $ExpectedRecoveryDatabases
        return $identity
    }

    function Test-RecoveryRunning {
        param([object]$OriginalBefore = $null, [string[]]$ExpectedRecoveryDatabases = @(), [switch]$RequirePreservedDatabase)
        Assert-RecoveryProtectedFiles
        Assert-RecoveryTreeAcl
        Assert-RecoveryRuntime
        $hostIdentity = Assert-CanitoRecoveryHost
        $pidFile = Join-Path $RecoveryRoot 'run/canito-recuperacion.pid'
        if ([int]([IO.File]::ReadAllText($pidFile).Trim()) -ne $hostIdentity.PID) { throw 'PID de archivo y proceso diferentes.' }
        if ($ExpectedRecoveryDatabases.Count -eq 0) {
            $ExpectedRecoveryDatabases = @(Get-ChildItem -LiteralPath (Join-Path $RecoveryRoot 'data') -Directory | Where-Object { Test-CanitoRecoveryDatabaseName $_.Name } | Select-Object -ExpandProperty Name)
        }
        if ($RequirePreservedDatabase -and $ExpectedRecoveryDatabases -cnotcontains (Get-CanitoRecoverySettings).PreservedDatabase) {
            $ExpectedRecoveryDatabases += (Get-CanitoRecoverySettings).PreservedDatabase
        }
        $identity = Read-RecoveryIdentity $ExpectedRecoveryDatabases
        $original = Read-RecoveryOriginalIdentity
        if ($null -ne $OriginalBefore) { Assert-RecoveryOriginalProcessUnchanged $OriginalBefore $original }
        $report = [ordered]@{ Status='RUNNING_VERIFIED'; PID=$hostIdentity.PID; Executable=$hostIdentity.Executable; Server=$identity; RuntimeFiles=134; ACL='OWNER_AND_SYSTEM'; Original=$original; ServiceRegistered=$false; VerifiedAt=(Get-Date).ToString('o') }
        Write-RecoveryFile (Join-Path $RecoveryRoot ('run/verification_' + [guid]::NewGuid().ToString('N') + '.json')) ($report | ConvertTo-Json -Depth 12)
        return $report
    }

    function Start-RecoveryInstance {
        param([switch]$Resume)
        if (-not (Test-Path -LiteralPath (Join-Path $RecoveryRoot 'run/initialized.json'))) { throw 'No existe cierre de inicialización segura.' }
        Assert-RecoveryProtectedFiles; Assert-RecoveryTreeAcl; Assert-RecoveryRuntime
        Assert-CanitoRecoveryConfigurationText ([IO.File]::ReadAllText((Join-Path $RecoveryRoot 'canito-recovery.ini')))
        if (Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ 3317) { throw '3317 ya está ocupado; no se inicia otra copia.' }
        $schemaDirectories = @(Get-ChildItem -LiteralPath (Join-Path $RecoveryRoot 'data') -Directory)
        foreach ($directory in $schemaDirectories) { $null = Assert-RecoveryPath $directory.FullName }
        $expectedSchemas = @($schemaDirectories | Where-Object { Test-CanitoRecoveryDatabaseName $_.Name } | Select-Object -ExpandProperty Name)
        if ($Resume) {
            $resumePlan = Get-CanitoRecoveryResumePlan @($schemaDirectories.Name) $true (Test-Path -LiteralPath (Join-Path $RecoveryRoot 'secrets/root.dpapi'))
            $expectedSchemas = @($resumePlan.ExpectedRecoveryDatabases)
        }
        $originalBefore = Read-RecoveryOriginalIdentity
        Write-RecoveryFile (Join-Path $RecoveryRoot ('run/start-before_' + [guid]::NewGuid().ToString('N') + '.json')) ($originalBefore | ConvertTo-Json -Depth 8)
        $server = [Diagnostics.Process]::new()
        $server.StartInfo = New-RecoveryProcessInfo (Join-Path $RecoveryRoot 'runtime/bin/mariadbd.exe') @('--defaults-file=' + (Join-Path $RecoveryRoot 'canito-recovery.ini'))
        $null = $server.Start()
        $server.StandardInput.Close()
        $outTask = $server.StandardOutput.ReadToEndAsync(); $errTask = $server.StandardError.ReadToEndAsync()
        $timer = [Diagnostics.Stopwatch]::StartNew()
        while (-not $server.HasExited -and $timer.Elapsed.TotalSeconds -lt 30) {
            $listeners = @(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object { $_.LocalPort -eq 3317 -and $_.OwningProcess -eq $server.Id })
            if ($listeners.Count -gt 0 -and (Test-Path -LiteralPath (Join-Path $RecoveryRoot 'run/canito-recuperacion.pid'))) { break }
            [Threading.Thread]::Sleep(200)
        }
        if ($server.HasExited) {
            Save-RecoveryDiagnostic 'server_start.stdout' $outTask.GetAwaiter().GetResult()
            Save-RecoveryDiagnostic 'server_start.stderr' $errTask.GetAwaiter().GetResult()
            throw 'El servidor se detuvo durante su primer arranque.'
        }
        if ($timer.Elapsed.TotalSeconds -ge 30) { throw ('No apareció escucha verificable en PID ' + $server.Id + '; no se termina ni reintenta.') }
        $report = Test-RecoveryRunning -OriginalBefore $originalBefore -ExpectedRecoveryDatabases $expectedSchemas -RequirePreservedDatabase:$Resume
        $report | ConvertTo-Json -Depth 12 -Compress
        $server.WaitForExit()
        Save-RecoveryDiagnostic 'server_end.stdout' $outTask.GetAwaiter().GetResult()
        Save-RecoveryDiagnostic 'server_end.stderr' $errTask.GetAwaiter().GetResult()
        if ($server.ExitCode -ne 0) { throw 'El servidor terminó con error; no se reinicia automáticamente.' }
    }

    Export-ModuleMember -Function Assert-RecoveryPath,New-RecoveryAcl,Get-RecoverySystemScripts,Get-RecoveryCredentialSql,New-RecoveryProcessInfo,Test-RecoveryPreflight,Initialize-RecoveryInstance,Start-RecoveryInstance,Test-RecoveryRunning,Save-RecoveryDiagnostic
}
Import-Module -ModuleInfo $recoveryModule -Force -DisableNameChecking

if (-not $LibraryOnly) {
    try {
        switch ($Action) {
            'Preflight' { Test-RecoveryPreflight | ConvertTo-Json -Depth 10 -Compress }
            'Initialize' { Initialize-RecoveryInstance | ConvertTo-Json -Depth 10 -Compress }
            'Start' { Start-RecoveryInstance }
            'Resume' { Start-RecoveryInstance -Resume }
            'Verify' { Test-RecoveryRunning -RequirePreservedDatabase | ConvertTo-Json -Depth 12 -Compress }
            default { throw 'Se requiere una acción explícita.' }
        }
    } catch {
        $failure = $_
        if (Test-Path -LiteralPath 'D:\canito_mariadb_recuperacion\logs') {
            Save-RecoveryDiagnostic ('failure_' + [guid]::NewGuid().ToString('N')) $failure.ToString()
        }
        [pscustomobject]@{Status='STOPPED';Action=$Action;Message='Error: no reparar, reintentar ni eliminar evidencia.';SafeReason=$failure.Exception.Message} | ConvertTo-Json -Compress
        exit 1
    }
}
