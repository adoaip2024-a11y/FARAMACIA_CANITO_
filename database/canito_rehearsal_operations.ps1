#requires -Version 7.4
param([switch]$ServerConsole)
$canitoModule = New-Module -Name CanitoRehearsalOperations -ArgumentList $PSScriptRoot -ScriptBlock {
param([string]$CanitoScriptRoot)
$ErrorActionPreference = 'Stop'

function Get-CanitoSettings {
    [pscustomobject]@{
        Root='D:\canito_mariadb_ensayo'; Data='D:\canito_mariadb_ensayo\data'
        Config='D:\canito_mariadb_ensayo\my.ini'; Template=(Join-Path $CanitoScriptRoot 'canito-rehearsal.ini')
        Runtime='D:\canito_mariadb_ensayo\runtime'
        Manifest=(Join-Path $CanitoScriptRoot 'canito-rehearsal-runtime.sha256.json')
        Binary='D:\canito_mariadb_ensayo\runtime\bin\mariadbd.exe'; Client='D:\canito_mariadb_ensayo\runtime\bin\mariadb.exe'
        Installer='D:\canito_mariadb_ensayo\runtime\bin\mariadb-install-db.exe'
        Php='D:\xampp\php\php.exe'; Runner=(Join-Path $CanitoScriptRoot 'canito_rehearsal.php')
        Operations=(Join-Path $CanitoScriptRoot 'canito_rehearsal_operations.ps1')
        Database='farmacia_verificacion_20261109_164129'; Port=3316
    }
}

function New-CanitoPrivateAcl {
    param([switch]$Directory)
    $owner = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
    $system = [System.Security.Principal.SecurityIdentifier]::new('S-1-5-18')
    if ($Directory) {
        $acl = [System.Security.AccessControl.DirectorySecurity]::new()
        $inheritance = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit'
    } else {
        $acl = [System.Security.AccessControl.FileSecurity]::new()
        $inheritance = [System.Security.AccessControl.InheritanceFlags]::None
    }
    $acl.SetOwner($owner)
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @($owner, $system) | Select-Object -Unique) {
        $rule = [System.Security.AccessControl.FileSystemAccessRule]::new($sid,
            [System.Security.AccessControl.FileSystemRights]::FullControl, $inheritance,
            [System.Security.AccessControl.PropagationFlags]::None,
            [System.Security.AccessControl.AccessControlType]::Allow)
        $acl.AddAccessRule($rule)
    }
    return $acl
}

function Assert-CanitoPrivateAcl {
    param([System.Security.AccessControl.FileSystemSecurity]$Acl, [switch]$AllowInherited)
    $owner = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $allowed = @($owner, 'S-1-5-18') | Select-Object -Unique
    if ((!$AllowInherited -and !$Acl.AreAccessRulesProtected) -or $Acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value -ne $owner) {
        throw 'La ACL debe tener propietario actual y herencia deshabilitada.'
    }
    $seen = @()
    foreach ($rule in $Acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])) {
        if ((!$AllowInherited -and $rule.IsInherited) -or $rule.IdentityReference.Value -notin $allowed -or
            $rule.AccessControlType -ne 'Allow' -or $rule.FileSystemRights -ne 'FullControl') {
            throw 'La ACL contiene permisos distintos de propietario y SYSTEM.'
        }
        $seen += $rule.IdentityReference.Value
    }
    if (@(Compare-Object ($allowed | Sort-Object) ($seen | Sort-Object -Unique)).Count -ne 0) {
        throw 'La ACL no contiene exactamente las identidades autorizadas.'
    }
}

function Assert-CanitoPrivateTree {
    $settings = Get-CanitoSettings
    Assert-CanitoPath $settings.Root | Out-Null
    Assert-CanitoPrivateAcl (Get-Acl -LiteralPath $settings.Root)
    foreach ($item in Get-ChildItem -LiteralPath $settings.Root -Recurse -Force -ErrorAction Stop) {
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Enlace no permitido en la instancia.' }
        Assert-CanitoPrivateAcl (Get-Acl -LiteralPath $item.FullName) -AllowInherited
    }
}

function Set-CanitoPrivateTree {
    $settings = Get-CanitoSettings
    Assert-CanitoPath $settings.Root | Out-Null
    $items = @((Get-Item -LiteralPath $settings.Root -Force)) + @(Get-ChildItem -LiteralPath $settings.Root -Recurse -Force -ErrorAction Stop)
    foreach ($item in $items) {
        Assert-CanitoPath $item.FullName | Out-Null
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'No se modifican permisos a través de enlaces.' }
    }
    foreach ($item in $items) {
        if ($item.PSIsContainer) {
            [IO.FileSystemAclExtensions]::SetAccessControl([IO.DirectoryInfo]::new($item.FullName), (New-CanitoPrivateAcl -Directory))
        } else {
            [IO.FileSystemAclExtensions]::SetAccessControl([IO.FileInfo]::new($item.FullName), (New-CanitoPrivateAcl))
        }
    }
    Assert-CanitoPrivateTree
}

function Assert-CanitoPath {
    param([string]$Path)
    $root = (Get-CanitoSettings).Root
    $absolute = [System.IO.Path]::GetFullPath($Path)
    if (!$absolute.Equals($root, [StringComparison]::OrdinalIgnoreCase) -and
        !$absolute.StartsWith($root + '\', [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Ruta fuera de la instancia independiente.'
    }
    $cursor = $absolute
    while ($cursor) {
        if (Test-Path -LiteralPath $cursor) {
            if ((Get-Item -LiteralPath $cursor -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) {
                throw 'No se permiten enlaces ni junctions en las rutas de ensayo.'
            }
        }
        $cursor = [IO.Path]::GetDirectoryName($cursor)
    }
    return $absolute
}

function New-CanitoPrivateDirectory {
    param([string]$Path)
    $absolute = Assert-CanitoPath $Path
    if (Test-Path -LiteralPath $absolute) { throw 'El directorio ya existe; no se reutilizará automáticamente.' }
    $drive = [IO.DriveInfo]::new([IO.Path]::GetPathRoot($absolute))
    if ($drive.DriveFormat -ne 'NTFS') { throw 'Se requiere NTFS.' }
    [IO.FileSystemAclExtensions]::Create([IO.DirectoryInfo]::new($absolute), (New-CanitoPrivateAcl -Directory))
    Assert-CanitoPrivateAcl (Get-Acl -LiteralPath $absolute)
}

function Write-CanitoPrivateFile {
    param([string]$Path, [string]$Content)
    $absolute = Assert-CanitoPath $Path
    Assert-CanitoPrivateAcl (Get-Acl -LiteralPath ([IO.Path]::GetDirectoryName($absolute)))
    $stream = $null
    $created = $false
    try {
        $stream = [IO.FileSystemAclExtensions]::Create([IO.FileInfo]::new($absolute),
            [IO.FileMode]::CreateNew, [System.Security.AccessControl.FileSystemRights]::Write,
            [IO.FileShare]::None, 4096, [IO.FileOptions]::WriteThrough, (New-CanitoPrivateAcl))
        $created = $true
        $bytes = [Text.UTF8Encoding]::new($false).GetBytes($Content)
        $stream.Write($bytes, 0, $bytes.Length)
        $stream.Dispose()
        $stream = $null
        Assert-CanitoPrivateAcl (Get-Acl -LiteralPath $absolute)
    } catch {
        if ($stream) { $stream.Dispose(); $stream = $null }
        if ($created -and (Test-Path -LiteralPath $absolute)) { Remove-Item -LiteralPath $absolute -Force -ErrorAction Stop }
        throw
    } finally {
        if ($bytes) { [Array]::Clear($bytes, 0, $bytes.Length) }
        if ($stream) { $stream.Dispose() }
    }
    return $absolute
}

function ConvertTo-CanitoOptionValue {
    param([string]$Value)
    if ($Value.Contains([char]0)) { throw 'Valor de opción inválido.' }
    $escaped = $Value.Replace('\', '\\').Replace('"', '\"')
    $escaped = $escaped.Replace([string][char]10, '\n').Replace([string][char]13, '\r').Replace([string][char]9, '\t').Replace([string][char]8, '\b')
    foreach ($character in $Value.ToCharArray()) {
        if ([char]::IsControl($character) -and [int]$character -notin @(8,9,10,13)) { throw 'Carácter de control no admitido en opciones.' }
    }
    return '"' + $escaped + '"'
}

function Get-CanitoClientOptions {
    param([PSCredential]$Credential)
    if ($Credential.UserName -cnotin @('root', 'canito_ensayo')) { throw 'Cuenta no autorizada.' }
    $password = $Credential.GetNetworkCredential().Password
    if (!$password) { throw 'Se requiere contraseña.' }
    try {
        $lines = @('[client]', 'protocol=TCP', 'host=127.0.0.1', 'port=3316',
        ('user=' + $Credential.UserName), ('password=' + (ConvertTo-CanitoOptionValue $password)),
        'plugin-dir=D:/canito_mariadb_ensayo/runtime/lib/plugin', 'local-infile=0', 'connect-timeout=5', 'default-character-set=utf8mb4')
        return ($lines -join [char]10) + [char]10
    } finally { $password = $null }
}

function New-CanitoProcessInfo {
    param([string]$FileName, [string[]]$Arguments)
    $info = [Diagnostics.ProcessStartInfo]::new()
    $info.FileName = $FileName
    $info.UseShellExecute = $false
    $info.WorkingDirectory = (Get-CanitoSettings).Root
    $info.CreateNoWindow = $true
    $info.StandardInputEncoding = [Text.UTF8Encoding]::new($false)
    foreach ($argument in $Arguments) { $info.ArgumentList.Add($argument) }
    foreach ($key in @('MYSQL_PWD', 'CANITO_REHEARSAL_PASSWORD', 'MYSQL_HOME',
        'MYSQL_GROUP_SUFFIX', 'MARIADB_GROUP_SUFFIX', 'MYSQL_TEST_LOGIN_FILE', 'MARIADB_NEW_DIRECTORY_SDDL', 'PHPRC', 'PHP_INI_SCAN_DIR')) {
        [void]$info.Environment.Remove($key)
    }
    $info.Environment['PATH'] = (Get-CanitoSettings).Runtime + '\bin;' + [Environment]::GetFolderPath('System') + ';' + $env:WINDIR
    return $info
}

function Invoke-CanitoPrivateProcess {
    param([string]$FileName, [string[]]$Arguments, [string]$InputText = '', [int]$Timeout = 30000)
    $info = New-CanitoProcessInfo $FileName $Arguments
    $info.RedirectStandardInput = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    $process = [Diagnostics.Process]::new()
    $process.StartInfo = $info
    try {
        [void]$process.Start()
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        $process.StandardInput.Write($InputText)
        $process.StandardInput.Close()
        if (!$process.WaitForExit($Timeout)) {
            throw ('Tiempo de espera excedido en PID ' + $process.Id + '; no se forzará su terminación.')
        }
        $output = $stdout.GetAwaiter().GetResult()
        $diagnostic = $stderr.GetAwaiter().GetResult()
        if ($process.ExitCode -ne 0 -or $diagnostic.Trim()) {
            throw ('Error en ' + [IO.Path]::GetFileName($FileName) + ', código ' + $process.ExitCode + '; revisar el registro privado, sin reintentar automáticamente.')
        }
        return $output
    } finally { $process.Dispose() }
}

function Get-CanitoNativeVerifier {
    param([PSCredential]$Credential)
    $sha = [Security.Cryptography.SHA1]::Create()
    $plain = $Credential.GetNetworkCredential().Password
    if (!$plain) { throw 'Se requiere contraseña nueva.' }
    try {
        $bytes = [Text.Encoding]::UTF8.GetBytes($plain)
        $first = $sha.ComputeHash($bytes)
        $second = $sha.ComputeHash($first)
        return '*' + [Convert]::ToHexString($second)
    } finally {
        foreach ($buffer in @($bytes, $first, $second)) {
            if ($buffer) { [Array]::Clear($buffer, 0, $buffer.Length) }
        }
        $plain = $null
        $sha.Dispose()
    }
}

function Get-CanitoBootstrapSql {
    param([PSCredential]$RootCredential)
    if ($RootCredential.UserName -cne 'root') { throw 'El bootstrap exige la cuenta local root.' }
    $verifier = Get-CanitoNativeVerifier $RootCredential
    $patch = @{plugin='mysql_native_password'; authentication_string=$verifier; account_locked=$false} | ConvertTo-Json -Compress
    $initial = @{access=[UInt64]::MaxValue; plugin='mysql_native_password'; authentication_string=$verifier; account_locked=$false} | ConvertTo-Json -Compress
    $locked = '{"account_locked":true}'
    $remove = '$.auth_or'
    return (@('USE mysql;',
        "UPDATE global_priv SET Priv=JSON_MERGE_PATCH(Priv,'$locked');",
        ("INSERT INTO global_priv (Host,User,Priv) VALUES ('127.0.0.1','root','$initial') " +
        "ON DUPLICATE KEY UPDATE Priv=JSON_MERGE_PATCH(JSON_REMOVE(Priv,'$remove'),'$patch');")) -join [char]10) + [char]10 + '-- end.'
}

function Get-CanitoAccountSql {
    param([PSCredential]$Credential)
    if ($Credential.UserName -cne 'canito_ensayo') { throw 'Cuenta de ensayo incorrecta.' }
    $plain = $Credential.GetNetworkCredential().Password
    if (!$plain -or $plain.Length -gt 4096 -or $plain.Contains([char]0)) { throw 'Contraseña de ensayo no admitida.' }
    $plain = $null
    $verifier = Get-CanitoNativeVerifier $Credential
    $grants = [IO.File]::ReadAllText((Join-Path $CanitoScriptRoot 'canito-rehearsal-grants.sql'))
    return "CREATE USER 'canito_ensayo'@'127.0.0.1' IDENTIFIED VIA mysql_native_password USING '$verifier' WITH MAX_USER_CONNECTIONS 1;" + [char]10 + $grants
}

function Assert-CanitoConfigText {
    param([string]$Text)
    $section = ''
    $values = @{}
    foreach ($line in ($Text -split '\r?\n')) {
        $line = $line.Trim()
        if (!$line -or $line.StartsWith('#') -or $line.StartsWith(';')) { continue }
        if ($line.StartsWith('!') -or $line.StartsWith('?')) { throw 'No se permiten includes.' }
        if ($line -match '^\[(.+)\]$') {
            $section = $Matches[1]
            if ($section -cne 'mariadbd') { throw 'Grupo de opciones no aprobado.' }
            continue
        }
        if ($section -ne 'mariadbd' -or $line -notmatch '^([a-z0-9_-]+)(?:=(.*))?$') { throw 'Opción no reconocida.' }
        $name = $Matches[1].Replace('_', '-')
        $value = if ($Matches.ContainsKey(2)) { $Matches[2].Trim() } else { '' }
        if ($values.ContainsKey($name)) { throw 'No se permiten opciones duplicadas.' }
        $values[$name] = $value
    }
    $expected = @{
        'plugin-dir'='D:/canito_mariadb_ensayo/runtime/lib/plugin'
        'basedir'='D:/canito_mariadb_ensayo/runtime'; 'datadir'='D:/canito_mariadb_ensayo/data'; 'port'='3316'
        'bind-address'='127.0.0.1'; 'skip-networking'='0'; 'named-pipe'='OFF'
        'skip-name-resolve'=''; 'socket'='CanitoEnsayo3316'; 'pid-file'='D:/canito_mariadb_ensayo/run/canito.pid'
        'log-error'='D:/canito_mariadb_ensayo/logs/canito.err'; 'tmpdir'='D:/canito_mariadb_ensayo/tmp'
        'secure-file-priv'='D:/canito_mariadb_ensayo/tmp'; 'local-infile'='0'; 'skip-symbolic-links'=''
        'skip-log-bin'=''; 'general-log'='0'; 'slow-query-log'='0'; 'skip-slave-start'=''
        'event-scheduler'='OFF'; 'read-only'='1'; 'server-id'='3316'; 'character-set-server'='utf8mb4'
        'collation-server'='utf8mb4_general_ci'; 'sql-mode'='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'
        'innodb-buffer-pool-size'='128M'; 'max-connections'='10'
    }
    if ($values.Count -ne $expected.Count) { throw 'El conjunto de opciones no coincide con el aprobado.' }
    foreach ($key in $expected.Keys) {
        if (!$values.ContainsKey($key) -or $values[$key] -cne $expected[$key]) { throw "Opción no aprobada: $key." }
    }
}

function Assert-CanitoEquivalentPath {
    param([string]$Actual, [string]$Expected)
    foreach ($value in @($Actual,$Expected)) {
        if ($value -notmatch '^[A-Za-z]:[\\/]' -or $value -match '(^|[\\/])\.\.?([\\/]|$)') {
            throw 'La ruta debe ser local, absoluta y sin segmentos relativos.'
        }
    }
    $actualPath = [IO.Path]::GetFullPath($Actual.Replace('/','\')).TrimEnd('\')
    $expectedPath = [IO.Path]::GetFullPath($Expected.Replace('/','\')).TrimEnd('\')
    if (!$actualPath.Equals($expectedPath,[StringComparison]::OrdinalIgnoreCase)) {
        throw 'La ruta no corresponde a la ubicación exacta autorizada.'
    }
}

function Assert-CanitoGeneratedIniText {
    param([string]$Text)
    $section = ''
    $serverLines = @()
    $extra = @{mysqld=@{}; client=@{}}
    foreach ($line in ($Text -split '\r?\n')) {
        $line = $line.Trim()
        if (!$line -or $line.StartsWith('#') -or $line.StartsWith(';')) { continue }
        if ($line.StartsWith('!') -or $line.StartsWith('?')) { throw 'Includes no permitidos en el my.ini generado.' }
        if ($line -match '^\[(.+)\]$') {
            $section = $Matches[1]
            if ($section -cnotin @('mariadbd','mysqld','client')) { throw 'Grupo generado no aprobado.' }
        }
        if ($section -eq 'mariadbd') { $serverLines += $line; continue }
        if ($line.StartsWith('[')) { continue }
        if (!$extra.ContainsKey($section) -or $line -notmatch '^([a-z_-]+)=(.*)$') { throw 'Parámetro generado inesperado.' }
        $key = $Matches[1].Replace('_','-')
        if ($extra[$section].ContainsKey($key)) { throw 'Parámetro generado duplicado.' }
        $extra[$section][$key] = $Matches[2].Trim()
    }
    Assert-CanitoConfigText ($serverLines -join [char]10)
    if ($extra.mysqld.Count -ne 2 -or
        $extra.mysqld.port -cne '3316' -or $extra.client.port -cne '3316') { throw 'El instalador generó otro destino.' }
    Assert-CanitoEquivalentPath $extra.mysqld.datadir 'D:/canito_mariadb_ensayo/data'
    foreach ($key in $extra.client.Keys) {
        if ($key -eq 'port') { continue }
        if ($key -ne 'plugin-dir') {
            throw 'Opción de cliente generada fuera de la instancia.'
        }
        Assert-CanitoEquivalentPath $extra.client[$key] 'D:/canito_mariadb_ensayo/runtime/lib/plugin'
        Assert-CanitoPath $extra.client[$key] | Out-Null
    }
}


function Get-CanitoRuntimeInventory {
    param([string]$Root)
    $entries = [Collections.Generic.List[object]]::new()
    foreach ($part in @('bin','share','lib')) {
        $folder = Join-Path $Root $part
        if (!(Test-Path -LiteralPath $folder)) {
            if ($part -eq 'lib') { continue }
            throw 'Falta un componente obligatorio del runtime.'
        }
        foreach ($item in @((Get-Item -LiteralPath $folder -Force)) + @(Get-ChildItem -LiteralPath $folder -Recurse -Force)) {
            if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Runtime con enlaces no admitido.' }
            if ($item.PSIsContainer) { continue }
            if ($item.Extension -iin @('.ini','.cnf')) { continue }
            $relative = [IO.Path]::GetRelativePath($Root,$item.FullName).Replace('\','/')
            $entries.Add([pscustomobject]@{path=$relative; bytes=$item.Length; sha256=(Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash.ToLowerInvariant()})
        }
    }
    return $entries.ToArray()
}
function Assert-CanitoRuntimeEntries {
    param([object[]]$Expected, [object[]]$Actual)
    $required = @('bin/mariadbd.exe','bin/mysqld.exe','bin/mariadb-install-db.exe','bin/mariadb.exe',
        'bin/mariadb-admin.exe','bin/server.dll','bin/VCRUNTIME140.dll','bin/VCRUNTIME140_1.dll','bin/MSVCP140.dll',
        'share/english/errmsg.sys','share/charsets/Index.xml')
    $maps = @()
    foreach ($entries in @(@{entries=$Expected},@{entries=$Actual})) {
        $map = [Collections.Generic.Dictionary[string,object]]::new([StringComparer]::OrdinalIgnoreCase)
        foreach ($entry in $entries.entries) {
            $path = [string]$entry.path
            if ($path -cnotmatch '^(bin|share|lib)/[^:\\]+$' -or $path -match '(^|/)\.\.?(/|$)' -or
                [IO.Path]::GetExtension($path) -iin @('.ini','.cnf') -or $map.ContainsKey($path) -or
                [string]$entry.sha256 -cnotmatch '^[0-9a-f]{64}$' -or [long]$entry.bytes -lt 0) {
                throw 'Manifiesto de runtime inválido o ambiguo.'
            }
            $map.Add($path,$entry)
        }
        foreach ($file in $required) {
            if (!$map.ContainsKey($file)) { throw 'Manifiesto incompleto: falta un componente requerido.' }
        }
        $maps += ,$map
    }
    if ($maps[0].Count -ne $maps[1].Count) { throw 'El runtime contiene archivos faltantes o adicionales.' }
    foreach ($path in $maps[0].Keys) {
        if (!$maps[1].ContainsKey($path) -or $maps[0][$path].path -cne $maps[1][$path].path -or
            $maps[0][$path].sha256 -cne $maps[1][$path].sha256 -or [long]$maps[0][$path].bytes -ne [long]$maps[1][$path].bytes) {
            throw 'SHA-256, tamaño o nombre del runtime no coincide.'
        }
    }
}
function Get-CanitoRuntimeManifest {
    $manifest = [IO.File]::ReadAllText((Get-CanitoSettings).Manifest) | ConvertFrom-Json
    if ($manifest.format -ne 1 -or $manifest.version -cne '10.11.16' -or
        $manifest.source -cne 'D:/xampp/mysql' -or $manifest.plugin_dir -cne 'lib/plugin') {
        throw 'Manifiesto de runtime no aprobado.'
    }
    Assert-CanitoRuntimeEntries $manifest.files $manifest.files
    return $manifest
}
function Assert-CanitoRuntimeCopy {
    $settings = Get-CanitoSettings
    $manifest = Get-CanitoRuntimeManifest
    $privateManifest = Join-Path $settings.Root 'runtime-manifest.json'
    if ((Get-FileHash -LiteralPath $settings.Manifest -Algorithm SHA256).Hash -cne
        (Get-FileHash -LiteralPath $privateManifest -Algorithm SHA256).Hash) { throw 'El manifiesto privado ha cambiado.' }
    foreach ($file in Get-ChildItem -LiteralPath $settings.Runtime -Recurse -Force) {
        if ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Enlace dentro del runtime.' }
        if ($file.Extension -iin @('.ini','.cnf')) { throw 'Configuración ajena dentro del runtime.' }
    }
    Assert-CanitoRuntimeEntries $manifest.files @(Get-CanitoRuntimeInventory $settings.Runtime)
    Assert-CanitoPath (Join-Path $settings.Runtime 'lib\plugin') | Out-Null
    if (!(Test-Path -LiteralPath (Join-Path $settings.Runtime 'lib\plugin') -PathType Container)) { throw 'Falta plugin_dir privado.' }
}
function Copy-CanitoRuntime {
    $settings = Get-CanitoSettings
    $manifest = Get-CanitoRuntimeManifest
    Assert-CanitoRuntimeEntries $manifest.files @(Get-CanitoRuntimeInventory 'D:\xampp\mysql')
    foreach ($entry in $manifest.files) {
        $target = Assert-CanitoPath (Join-Path $settings.Runtime $entry.path)
        $directories = [Collections.Generic.Stack[string]]::new()
        $parent = [IO.Path]::GetDirectoryName($target)
        while (!(Test-Path -LiteralPath $parent)) {
            $directories.Push($parent)
            $parent = [IO.Path]::GetDirectoryName($parent)
        }
        while ($directories.Count) { New-CanitoPrivateDirectory $directories.Pop() }
        Copy-Item -LiteralPath (Join-Path 'D:\xampp\mysql' $entry.path) -Destination $target -ErrorAction Stop
    }
    foreach ($relative in @('lib','lib\plugin')) {
        $directory = Join-Path $settings.Runtime $relative
        if (!(Test-Path -LiteralPath $directory)) { New-CanitoPrivateDirectory $directory }
    }
    [void](Write-CanitoPrivateFile (Join-Path $settings.Root 'runtime-manifest.json') ([IO.File]::ReadAllText($settings.Manifest)))
    Set-CanitoPrivateTree
    Assert-CanitoRuntimeCopy
}

function Assert-CanitoServerHelpResult {
    param([int]$ExitCode, [string]$Output, [string]$Diagnostic, [bool]$EmptyData)
    if ($ExitCode -ne 0 -or $Output -notmatch '10\.11\.16-MariaDB' -or
        $Output -match '(?im)^\s*--shared-memory(?:[=\s]|$)') {
        throw 'La ayuda no corresponde al binario y las capacidades auditadas.'
    }
    $warnings = 0
    foreach ($line in ($Diagnostic -split '\r?\n')) {
        if (!$line.Trim()) { continue }
        if ($EmptyData -and $line -match '^[0-9 :.\-T+Z]*\[Warning\] Could not open mysql\.plugin table: "Table ''mysql\.plugin'' doesn''t exist"\. Some options may be missing from the help text$') {
            $warnings++
        } else { throw 'La validación de opciones informó un diagnóstico no aprobado.' }
    }
    $header = [regex]::Match($Output,'(?m)^Variables\s')
    if (!$header.Success) { throw 'La ayuda no contiene los valores efectivos de configuración.' }
    $values = @{}
    foreach ($match in [regex]::Matches($Output.Substring($header.Index),'(?m)^([a-z][a-z0-9_-]*)[ \t]+([^\r\n]*)$')) {
        $key = $match.Groups[1].Value.Replace('_','-')
        if ($values.ContainsKey($key)) { throw 'Valores de ayuda duplicados.' }
        $values[$key] = $match.Groups[2].Value.Trim()
    }
    foreach ($pair in @{'port'='3316';'server-id'='3316';'bind-address'='127.0.0.1'}.GetEnumerator()) {
        if (!$values.ContainsKey($pair.Key) -or $values[$pair.Key] -cne $pair.Value) { throw 'La ayuda indica otro servidor o puerto.' }
    }
    foreach ($key in @('named-pipe','skip-networking')) {
        if (!$values.ContainsKey($key) -or $values[$key].ToUpperInvariant() -notin @('FALSE','OFF','0')) {
            throw 'Protocolos de la instancia incompatibles con TCP local.'
        }
    }
    $paths = @{
        'basedir'='D:/canito_mariadb_ensayo/runtime'; 'datadir'='D:/canito_mariadb_ensayo/data'
        'plugin-dir'='D:/canito_mariadb_ensayo/runtime/lib/plugin'; 'pid-file'='D:/canito_mariadb_ensayo/run/canito.pid'
        'tmpdir'='D:/canito_mariadb_ensayo/tmp'; 'log-error'='D:/canito_mariadb_ensayo/logs/canito.err'
    }
    foreach ($key in $paths.Keys) {
        if (!$values.ContainsKey($key) -or !$values[$key].Replace('\','/').TrimEnd('/').Equals($paths[$key],[StringComparison]::OrdinalIgnoreCase)) {
            throw 'La ayuda indica rutas ajenas al laboratorio.'
        }
    }
    return [pscustomobject]@{configuration='VALID';version='10.11.16';shared_memory_option=$false;expected_empty_data_warnings=$warnings}
}

function Test-CanitoServerConfiguration {
    $settings = Get-CanitoSettings
    Assert-CanitoPrivateTree
    Assert-CanitoRuntimeCopy
    Assert-CanitoConfigText ([IO.File]::ReadAllText($settings.Config))
    $empty = @(Get-ChildItem -LiteralPath $settings.Data -Force).Count -eq 0
    $info = New-CanitoProcessInfo $settings.Binary @("--defaults-file=$($settings.Config)",'--verbose','--help')
    $info.RedirectStandardInput = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    $process = [Diagnostics.Process]::new()
    $process.StartInfo = $info
    try {
        [void]$process.Start()
        $process.StandardInput.Close()
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        if (!$process.WaitForExit(30000)) { throw 'La ayuda no terminó; no se reintentará ni forzará su terminación.' }
        return Assert-CanitoServerHelpResult $process.ExitCode ($stdout.GetAwaiter().GetResult()) ($stderr.GetAwaiter().GetResult()) $empty
    } catch { throw 'La comprobación de configuración se detuvo; no se inició un servidor de escucha.' }
    finally { $process.Dispose() }
}

function Assert-CanitoEmptyResumeState {
    param([object]$State)
    $expected = @{root='D:\canito_mariadb_ensayo'; data_items=0; secret_items=0; generated_ini=$false;
        bootstrap_marker=$false; pid_file=$false; lab_processes=0; port_3316_listeners=0; runtime_verified=$true; acl_verified=$true}
    foreach ($key in $expected.Keys) {
        if ($null -eq $State.PSObject.Properties[$key] -or $State.$key -cne $expected[$key]) {
            throw 'El laboratorio no es un intento vacío y seguro; no se permite reanudar ni sobrescribir.'
        }
    }
}

function Assert-CanitoResumableLaboratory {
    $settings = Get-CanitoSettings
    Assert-CanitoPrivateTree
    Assert-CanitoRuntimeCopy
    Assert-CanitoConfigText ([IO.File]::ReadAllText($settings.Config))
    foreach ($relative in @('data','run','logs','tmp','secrets','laravel-storage/framework/cache/data',
        'laravel-storage/framework/views','laravel-storage/framework/sessions','laravel-storage/logs')) {
        $path = Assert-CanitoPath (Join-Path $settings.Root $relative)
        if (!(Test-Path -LiteralPath $path -PathType Container)) { throw 'Falta una ruta del intento vacío.' }
    }
    Assert-CanitoEmptyResumeState ([pscustomobject]@{
        root=$settings.Root; data_items=@(Get-ChildItem -LiteralPath $settings.Data -Force).Count
        secret_items=@(Get-ChildItem -LiteralPath (Join-Path $settings.Root 'secrets') -Force).Count
        generated_ini=(Test-Path -LiteralPath (Join-Path $settings.Data 'my.ini'))
        bootstrap_marker=(Test-Path -LiteralPath (Join-Path $settings.Root 'bootstrap-complete.json'))
        pid_file=(Test-Path -LiteralPath (Join-Path $settings.Root 'run/canito.pid'))
        lab_processes=@(Get-Process | Where-Object {$_.Path -and $_.Path.StartsWith($settings.Root+'\',[StringComparison]::OrdinalIgnoreCase)}).Count
        port_3316_listeners=@(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object LocalPort -EQ 3316).Count
        runtime_verified=$true; acl_verified=$true
    })
    if ((Get-FileHash -LiteralPath $settings.Config -Algorithm SHA256).Hash -cne
        (Get-FileHash -LiteralPath $settings.Template -Algorithm SHA256).Hash) { throw 'La configuración privada difiere de la revisada.' }
}

function Initialize-CanitoRehearsal {
    param([PSCredential]$RootCredential, [switch]$ResumeEmptyLaboratory)
    $initializationLock = $null
    try {
        $settings = Get-CanitoSettings
        if ($ResumeEmptyLaboratory) {
            Assert-CanitoResumableLaboratory
        } elseif (Test-Path -LiteralPath $settings.Root) {
            throw 'La instancia ya existe; detenerse.'
        }
        if (Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object LocalPort -EQ 3316) { throw 'Puerto ocupado.' }
        $configuration = [IO.File]::ReadAllText($settings.Template)
        Assert-CanitoConfigText $configuration
        $sql = Get-CanitoBootstrapSql $RootCredential
        if (!$ResumeEmptyLaboratory) {
            New-CanitoPrivateDirectory $settings.Root
            New-CanitoPrivateDirectory $settings.Runtime
            Copy-CanitoRuntime
            foreach ($part in @('data','run','logs','tmp','secrets','laravel-storage','laravel-storage/framework',
                'laravel-storage/framework/cache','laravel-storage/framework/cache/data',
                'laravel-storage/framework/views','laravel-storage/framework/sessions','laravel-storage/logs')) {
                New-CanitoPrivateDirectory (Join-Path $settings.Root $part)
            }
            [void](Write-CanitoPrivateFile $settings.Config $configuration)
        }
        $lockPath = Assert-CanitoPath (Join-Path $settings.Root 'run\initialization.lock')
        $initializationLock = [IO.File]::Open($lockPath,[IO.FileMode]::OpenOrCreate,[IO.FileAccess]::ReadWrite,[IO.FileShare]::None)
        Assert-CanitoPrivateAcl (Get-Acl -LiteralPath $lockPath) -AllowInherited
        [void](Test-CanitoServerConfiguration)
        if ($ResumeEmptyLaboratory) { Assert-CanitoResumableLaboratory }
        [void](Invoke-CanitoPrivateProcess $settings.Installer @("--datadir=$($settings.Data)", '--port=3316', "--config=$($settings.Config)") -Timeout 120000)
        $generated = Join-Path $settings.Data 'my.ini'
        if (!(Test-Path -LiteralPath $generated)) { throw 'Falta el my.ini generado; detenerse.' }
        Assert-CanitoGeneratedIniText ([IO.File]::ReadAllText($generated))
        Assert-CanitoPath $settings.Data | Out-Null
        Set-CanitoPrivateTree
        Assert-CanitoConfigText ([IO.File]::ReadAllText($settings.Config))
        [void](Invoke-CanitoPrivateProcess $settings.Binary @("--defaults-file=$($settings.Config)", '--bootstrap', '--skip-networking', '--skip-log-bin') -InputText $sql -Timeout 120000)
        $sql = $null
        Assert-CanitoRuntimeCopy
        Set-CanitoPrivateTree
        [void](Write-CanitoPrivateFile (Join-Path $settings.Root 'bootstrap-complete.json') '{"port":3316,"server_id":3316,"offline_credentials":true}')
    } catch {
        throw 'Inicialización de ensayo detenida; revisar el estado privado antes de decidir la recuperación.'
    } finally {
        $sql = $null
        if ($initializationLock) { $initializationLock.Dispose() }
    }
}

function Assert-CanitoListeningProcess {
    $settings = Get-CanitoSettings
    $file = Join-Path $settings.Root 'run\canito.pid'
    Assert-CanitoPath $file | Out-Null
    $serverProcessId = 0
    if (![int]::TryParse(([IO.File]::ReadAllText($file)).Trim(), [ref]$serverProcessId) -or $serverProcessId -le 0) { throw 'PID inválido.' }
    $process = Get-Process -Id $serverProcessId -ErrorAction Stop
    if (!$process.Path.Equals($settings.Binary, [StringComparison]::OrdinalIgnoreCase)) { throw 'El PID corresponde a otro ejecutable.' }
    $listeners = @(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object OwningProcess -EQ $serverProcessId)
    if ($listeners.Count -ne 1 -or $listeners[0].LocalPort -ne 3316 -or $listeners[0].LocalAddress -ne '127.0.0.1') {
        throw 'El proceso no escucha exclusivamente en 127.0.0.1:3316.'
    }
    return $serverProcessId
}


function ConvertFrom-CanitoServerSwitch {
    param([object]$Value)
    if ($Value -is [bool]) { return [int]$Value }
    if ($null -ne $Value) {
        switch -CaseSensitive ($Value.ToString().ToUpperInvariant()) {
            'ON' { return 1 }
            '1' { return 1 }
            'OFF' { return 0 }
            '0' { return 0 }
        }
    }
    throw 'Indicador de seguridad del servidor no reconocido.'
}

function Assert-CanitoNativeIdentity {
    param([object]$Identity, [string]$Username)
    $settings = Get-CanitoSettings
    foreach ($pair in @{datadir=$settings.Data;basedir=$settings.Runtime;plugin_dir=(Join-Path $settings.Runtime 'lib\plugin');pid_file=(Join-Path $settings.Root 'run\canito.pid')}.GetEnumerator()) {
        Assert-CanitoEquivalentPath ([string]$Identity.($pair.Key)) $pair.Value
    }
    if ($Username -cnotin @('root','canito_ensayo') -or $Identity.connection_id -le 0 -or $Identity.port -ne 3316 -or $Identity.server_id -ne 3316 -or
        $Identity.bind -cne '127.0.0.1' -or
        $Identity.account -cne ($Username + '@127.0.0.1') -or $Identity.hostname -ine [Environment]::MachineName -or
        (ConvertFrom-CanitoServerSwitch $Identity.read_only) -ne 1 -or (ConvertFrom-CanitoServerSwitch $Identity.skip_grants) -ne 0 -or
        $Identity.version -cnotmatch '^10\.11\.16-MariaDB(?:[-+].*)?$') {
        throw 'Identidad del servidor independiente rechazada.'
    }
}
function Open-CanitoSession {
    param([string]$OptionsFile)
    $settings = Get-CanitoSettings
    $info = New-CanitoProcessInfo $settings.Client @("--defaults-file=$OptionsFile", '--batch', '--raw',
        '--skip-column-names', '--unbuffered', '--skip-reconnect', '--abort-source-on-error')
    $info.RedirectStandardInput = $true
    $info.RedirectStandardOutput = $true
    $info.RedirectStandardError = $true
    $process = [Diagnostics.Process]::new()
    $process.StartInfo = $info
    [void]$process.Start()
    return @{process=$process; errors=$process.StandardError.ReadToEndAsync()}
}
function Read-CanitoSessionResult {
    param([hashtable]$Session, [int]$Timeout=30000)
    $task = $Session.process.StandardOutput.ReadLineAsync()
    if (!$task.Wait($Timeout)) { throw 'Tiempo de espera del cliente agotado; no se reintentará.' }
    $line = $task.GetAwaiter().GetResult()
    if (!$line -or $line.Length -gt 1048576) { throw 'Respuesta del cliente incompleta.' }
    try { return ($line | ConvertFrom-Json -ErrorAction Stop) } catch { throw 'Respuesta del cliente rechazada.' }
}
function Invoke-CanitoSessionQuery {
    param([hashtable]$Session, [string]$Sql, [int]$Timeout=30000)
    if ($Session.process.HasExited) { throw 'La sesión verificada se ha cerrado; se prohíbe reconectar.' }
    $Session.process.StandardInput.WriteLine($Sql.TrimEnd(';')+';')
    $Session.process.StandardInput.Flush()
    return Read-CanitoSessionResult $Session $Timeout
}
function Invoke-CanitoSessionStatement {
    param([hashtable]$Session, [string]$Sql, [int]$Timeout=30000)
    $Session.process.StandardInput.WriteLine($Sql)
    $result = Invoke-CanitoSessionQuery $Session "SELECT JSON_OBJECT('canito_ack',1)" $Timeout
    if ($result.canito_ack -ne 1) { throw 'No se confirmó la operación en la sesión fijada.' }
}
function Close-CanitoSession {
    param([hashtable]$Session)
    if (!$Session) { return }
    try {
        if (!$Session.process.HasExited) {
            $Session.process.StandardInput.Close()
            if (!$Session.process.WaitForExit(10000)) { throw 'Cliente pendiente; revisar su PID, sin forzar ni reconectar.' }
        }
        if ($Session.process.ExitCode -ne 0 -or $Session.errors.GetAwaiter().GetResult().Trim()) {
            throw 'El cliente informó un error; se detiene la etapa sin mostrar diagnósticos sensibles.'
        }
    } finally { $Session.process.Dispose() }
}
function Send-CanitoShutdown {
    param([hashtable]$Session)
    if (!$Session.identity -or $Session.process.HasExited) { throw 'No existe una sesión verificada para apagar.' }
    Assert-CanitoNativeIdentity $Session.identity 'root'
    $Session.process.StandardInput.WriteLine('SHUTDOWN;')
    $Session.process.StandardInput.Close()
}
function ConvertTo-CanitoSqlLiteral {
    param([string]$Text)
    if ($Text.Contains([char]0)) { throw 'Identificador de cuenta rechazado.' }
    return "'" + $Text.Replace('\','\\').Replace("'","''") + "'"
}
function Remove-CanitoInheritedGrants {
    param([hashtable]$Session)
    $result = Invoke-CanitoSessionQuery $Session "SELECT JSON_OBJECT('rows',COALESCE(JSON_ARRAYAGG(JSON_OBJECT('username',username,'host',host,'scope',scope,'schema_name',schema_name,'table_name',table_name)),JSON_ARRAY())) FROM mysql.canito_fence_grants WHERE scope IN ('ROLE','PROXY')"
    foreach ($grant in $result.rows) {
        $account = (ConvertTo-CanitoSqlLiteral $grant.username) + '@' + (ConvertTo-CanitoSqlLiteral $grant.host)
        if ($grant.scope -ceq 'ROLE') {
            $sql = 'REVOKE ' + (ConvertTo-CanitoSqlLiteral $grant.table_name) + ' FROM ' + $account + ';'
        } elseif ($grant.scope -ceq 'PROXY') {
            $sql = 'REVOKE PROXY ON ' + (ConvertTo-CanitoSqlLiteral $grant.table_name) + '@' +
                (ConvertTo-CanitoSqlLiteral $grant.schema_name) + ' FROM ' + $account + ';'
        } else { throw 'Metadatos de herencia rechazados.' }
        Invoke-CanitoSessionStatement $Session $sql
    }
}
function Invoke-CanitoNative {
    param([PSCredential]$Credential, [ValidateSet('Check','Shutdown','Restore','PrepareAccount','Seal')] [string]$Action = 'Check', [PSCredential]$AccountCredential)
    $settings = Get-CanitoSettings
    $file = $null
    $session = $null
    try {
        Assert-CanitoPrivateTree
        Assert-CanitoRuntimeCopy
        Assert-CanitoConfigText ([IO.File]::ReadAllText($settings.Config))
        $before = Assert-CanitoListeningProcess
        $started = (Get-Process -Id $before).StartTime.ToUniversalTime().Ticks
        $file = Write-CanitoPrivateFile (Join-Path $settings.Root ('secrets\client-' + [guid]::NewGuid().ToString('N') + '.cnf')) (Get-CanitoClientOptions $Credential)
        $session = Open-CanitoSession $file
        $sql = "SELECT JSON_OBJECT('connection_id',CONNECTION_ID(),'port',@@port,'server_id',@@server_id,'datadir',REPLACE(@@datadir,CHAR(92),'/'),'basedir',REPLACE(@@basedir,CHAR(92),'/'),'plugin_dir',REPLACE(@@plugin_dir,CHAR(92),'/'),'pid_file',REPLACE(@@pid_file,CHAR(92),'/'),'hostname',@@hostname,'bind',@@bind_address,'account',CURRENT_USER(),'version',VERSION(),'read_only',CAST(@@GLOBAL.read_only AS UNSIGNED),'skip_grants',CAST(@@GLOBAL.skip_grant_tables AS UNSIGNED))"
        $identity = Invoke-CanitoSessionQuery $session $sql
        Assert-CanitoNativeIdentity $identity $Credential.UserName
        $serverProcessId = Assert-CanitoListeningProcess
        if ($before -ne $serverProcessId -or (Get-Process -Id $serverProcessId).StartTime.ToUniversalTime().Ticks -ne $started) {
            throw 'Cambió el proceso durante la comprobación; no se ejecutará ninguna operación.'
        }
        $session.identity = $identity
        if ($Action -ne 'Check' -and $Credential.UserName -cne 'root') {
            throw 'Las operaciones administrativas requieren root local antes del cierre I4.'
        }
        if ($Action -eq 'Shutdown') {
            # Identity and SHUTDOWN share this exact client session; no reconnect or second admin client.
            Send-CanitoShutdown $session
            $closing = $session
            $session = $null
            Close-CanitoSession $closing
            $remaining = Get-Process -Id $serverProcessId -ErrorAction SilentlyContinue
            if ($remaining -and $remaining.StartTime.ToUniversalTime().Ticks -eq $started) {
                Wait-Process -Id $serverProcessId -Timeout 60 -ErrorAction Stop
            }
        } elseif ($Action -eq 'Restore') {
            $backup = 'D:/respaldos_canito/farmacia_antes_20261109_164129.sql'
            if ((Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash -ine '47c86abe3a376b7c528ee4031ce6a0712cd8e815f8dc3bf898fc8114faec4748') { throw 'SHA-256 incorrecto.' }
            $exists = Invoke-CanitoSessionQuery $session "SELECT JSON_OBJECT('n',COUNT(*)) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$($settings.Database)'"
            if ($exists.n -ne 0) { throw 'La base de destino ya existe; no se modificará.' }
            Invoke-CanitoSessionStatement $session "CREATE DATABASE $($settings.Database) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
            Invoke-CanitoSessionStatement $session ("USE $($settings.Database);" + [char]10 + "SOURCE $backup;") 120000
        } elseif ($Action -eq 'PrepareAccount') {
            if (!$AccountCredential) { throw 'Falta la credencial nueva de ensayo.' }
            $metadata = [IO.File]::ReadAllText((Join-Path $CanitoScriptRoot 'canito-rehearsal-metadata.sql'))
            Invoke-CanitoSessionStatement $session $metadata
            Remove-CanitoInheritedGrants $session
            Invoke-CanitoSessionStatement $session (Get-CanitoAccountSql $AccountCredential)
            $views = Invoke-CanitoSessionQuery $session "SELECT JSON_OBJECT('n',COUNT(*)) FROM information_schema.VIEWS WHERE TABLE_SCHEMA='mysql' AND TABLE_NAME IN ('canito_fence_accounts','canito_fence_grants') AND DEFINER='canito_fence_owner@localhost' AND SECURITY_TYPE='DEFINER'"
            if ($views.n -ne 2) { throw 'Las vistas no tienen el propietario y la seguridad aprobados.' }
        } elseif ($Action -eq 'Seal') {
            $safe = Invoke-CanitoSessionQuery $session "SELECT JSON_OBJECT('n',(SELECT COUNT(*) FROM mysql.canito_fence_grants WHERE scope IN ('ROLE','PROXY') OR username IN (SELECT username FROM mysql.canito_fence_accounts WHERE is_role='Y'))+(SELECT COUNT(*) FROM mysql.canito_fence_accounts WHERE (is_role='Y' AND global_access<>0) OR (is_role='N' AND username NOT IN ('root','canito_ensayo') AND locked NOT IN ('true','1')))+(SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID()))"
            if ($safe.n -ne 0) { throw 'Persisten privilegios heredados, cuentas o sesiones externas.' }
            Invoke-CanitoSessionStatement $session "ALTER USER 'root'@'127.0.0.1' ACCOUNT LOCK;"
        } else {
            return [pscustomobject]@{Port=3316; ServerId=3316; ProcessId=$serverProcessId; Account=$identity.account}
        }
    } catch {
        throw 'Operación de ensayo detenida. No se publican credenciales, SQL, rutas temporales ni diagnósticos del cliente.'
    } finally {
        try { if ($session) { Close-CanitoSession $session } } finally {
            try {
            if ($file -and (Test-Path -LiteralPath $file)) {
                Assert-CanitoPath $file | Out-Null
                Remove-Item -LiteralPath $file -Force -ErrorAction Stop
            }
            } catch { throw 'No se pudo retirar la credencial temporal privada; detenerse y revisar su ACL sin imprimir su contenido.' }
        }
    }
}

function Start-CanitoRehearsal {
    $settings = Get-CanitoSettings
    if (!(Test-Path -LiteralPath (Join-Path $settings.Root 'bootstrap-complete.json'))) { throw 'Falta el bootstrap offline seguro.' }
    Assert-CanitoConfigText ([IO.File]::ReadAllText($settings.Config))
    Assert-CanitoPrivateTree
    Assert-CanitoRuntimeCopy
    if (Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object LocalPort -EQ 3316) { throw 'Puerto ocupado.' }
    Start-Process -FilePath (Join-Path $PSHOME 'pwsh.exe') -ArgumentList @(
        '-NoProfile', '-NoExit', '-File', ('"' + $settings.Operations + '"'), '-ServerConsole'
    ) -WindowStyle Normal -Environment @{
        MYSQL_PWD=$null; CANITO_REHEARSAL_PASSWORD=$null; MYSQL_HOME=$null;
        MYSQL_GROUP_SUFFIX=$null; MARIADB_GROUP_SUFFIX=$null; MARIADB_NEW_DIRECTORY_SDDL=$null
    } | Out-Null
}


function Get-CanitoPhpArguments {
    param([ValidateSet('maintenance','check','stage')][string]$Action='check', [ValidateRange(1,12)][int]$Stage=1)
    $arguments = @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0',
        '-d','log_errors=0','-d','html_errors=0','-d','error_log=D:/canito_mariadb_ensayo/logs/php-runner.log',
        (Get-CanitoSettings).Runner)
    if ($Action -eq 'stage') { $arguments += @("--stage=$Stage",'--execute') } else { $arguments += "--$Action" }
    return $arguments
}
function ConvertFrom-CanitoLaravelReport {
    param([string]$Text, [string]$Action, [int]$Stage)
    try { $report = $Text | ConvertFrom-Json -AsHashtable -ErrorAction Stop } catch { throw 'Salida Laravel rechazada.' }
    $expected = @('status','action','database','port')
    if ($Action -eq 'check') { $expected += 'protected_rows_sha256' }
    if ($Action -eq 'stage') { $expected += 'stage' }
    if ($report -isnot [Collections.IDictionary] -or $report.Count -ne $expected.Count -or
        @($report.Keys | Where-Object { $_ -cnotin $expected }).Count -or $report.status -cne 'OK' -or
        $report.action -cne $Action -or $report.database -cne (Get-CanitoSettings).Database -or $report.port -ne 3316 -or
        ($Action -eq 'stage' -and $report.stage -ne $Stage)) { throw 'Salida Laravel fuera del contrato seguro.' }
    if ($Action -eq 'check') {
        $hashes = $report.protected_rows_sha256
        if ($hashes -isnot [Collections.IDictionary] -or $hashes.Count -ne 3) { throw 'Huellas incompletas.' }
        foreach ($name in @('empleado','rol','usuario')) {
            if ([string]$hashes[$name] -cnotmatch '^[0-9a-f]{64}$') { throw 'Huella inválida.' }
        }
    }
    return $report
}
function Invoke-CanitoLaravel {
    param([PSCredential]$Credential, [ValidateSet('maintenance','check','stage')] [string]$Action='check', [ValidateRange(1,12)] [int]$Stage=1)
    $process = $null
    $password = $null
    try {
        if ($Credential.UserName -cne 'canito_ensayo') { throw 'Cuenta no autorizada.' }
        $settings = Get-CanitoSettings
        Assert-CanitoPrivateTree
        Assert-CanitoRuntimeCopy
        $info = New-CanitoProcessInfo $settings.Php (Get-CanitoPhpArguments $Action $Stage)
        $info.RedirectStandardInput = $true
        $info.RedirectStandardOutput = $true
        $info.RedirectStandardError = $true
        $info.Environment['CANITO_EXECUTION_MODE'] = 'REHEARSAL'
        $info.Environment['CANITO_BACKUP_EVIDENCE'] = Join-Path $settings.Root 'evidencia.json'
        $process = [Diagnostics.Process]::new()
        $process.StartInfo = $info
        $password = $Credential.GetNetworkCredential().Password
        if (!$password) { throw 'Se requiere contraseña.' }
        [void]$process.Start()
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        $process.StandardInput.WriteLine((@{username='canito_ensayo';password=$password} | ConvertTo-Json -Compress))
        $process.StandardInput.Close()
        $process.WaitForExit()
        $output = $stdout.GetAwaiter().GetResult()
        $diagnostic = $stderr.GetAwaiter().GetResult()
        if ($process.ExitCode -ne 0 -or $diagnostic.Trim()) { throw 'El auxiliar Laravel se detuvo.' }
        return ConvertFrom-CanitoLaravelReport $output $Action $Stage
    } catch {
        throw 'Laravel detenido. No se publican mensajes originales, argumentos de excepciones ni salidas de Artisan.'
    } finally {
        $password = $null
        $output = $null
        $diagnostic = $null
        if ($process) { $process.Dispose() }
    }
}
function Invoke-CanitoServerConsole {
    $process = $null
    try {
        $settings = Get-CanitoSettings
        if (!(Test-Path -LiteralPath (Join-Path $settings.Root 'bootstrap-complete.json'))) { throw 'Falta bootstrap seguro.' }
        Assert-CanitoConfigText ([IO.File]::ReadAllText($settings.Config))
        Assert-CanitoPrivateTree
        Assert-CanitoRuntimeCopy
        if (Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ 3316) { throw 'Puerto ocupado.' }
        $Host.UI.RawUI.WindowTitle = 'Farmacia Canito - ENSAYO 127.0.0.1:3316'
        Write-Host 'Instancia de ENSAYO. Ctrl+C solicita detención normal; no cierre esta ventana a la fuerza.'
        $info = New-CanitoProcessInfo $settings.Binary @("--defaults-file=$($settings.Config)")
        $info.CreateNoWindow = $false
        $info.RedirectStandardInput = $true
        $info.RedirectStandardOutput = $true
        $info.RedirectStandardError = $true
        $process = [Diagnostics.Process]::new()
        $process.StartInfo = $info
        [void]$process.Start()
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()
        $process.WaitForExit()
        if ($process.ExitCode -ne 0) { throw 'MariaDB se detuvo con error.' }
        [void]$stdout.GetAwaiter().GetResult()
        [void]$stderr.GetAwaiter().GetResult()
    } catch { throw 'Consola de ensayo detenida; revisar únicamente los registros privados.' }
    finally { if ($process) { $process.Dispose() } }
}

Export-ModuleMember -Function Get-CanitoSettings,New-CanitoPrivateAcl,Assert-CanitoPrivateAcl,
    Assert-CanitoPrivateTree,Assert-CanitoPath,ConvertTo-CanitoOptionValue,New-CanitoProcessInfo,
    Assert-CanitoConfigText,Assert-CanitoGeneratedIniText,Get-CanitoRuntimeInventory,
    Assert-CanitoRuntimeEntries,Get-CanitoRuntimeManifest,Assert-CanitoRuntimeCopy,
    Assert-CanitoNativeIdentity,Get-CanitoPhpArguments,ConvertFrom-CanitoLaravelReport,
    Assert-CanitoServerHelpResult,Test-CanitoServerConfiguration,Assert-CanitoEmptyResumeState,Assert-CanitoResumableLaboratory,
    Initialize-CanitoRehearsal,Start-CanitoRehearsal,Invoke-CanitoNative,Invoke-CanitoLaravel,Invoke-CanitoServerConsole
}
Import-Module -ModuleInfo $canitoModule -Force -DisableNameChecking
if ($ServerConsole) { Invoke-CanitoServerConsole }
