# Read-only preparation. This file has NO initialization, copy, start, stop or SQL executor.
Set-StrictMode -Version Latest
$script:CanitoRecoveryPreparationDirectory = $PSScriptRoot

function Get-CanitoRecoverySettings {
    [pscustomobject]@{
        Root = 'D:/canito_mariadb_recuperacion'
        Config = 'D:/canito_mariadb_recuperacion/canito-recovery.ini'
        Template = (Join-Path $script:CanitoRecoveryPreparationDirectory 'canito-recovery.ini')
        RuntimeManifest = (Join-Path $script:CanitoRecoveryPreparationDirectory 'canito-rehearsal-runtime.sha256.json')
        Port = 3317; ServerId = 3317
        PreservedDatabase = 'farmacia_recuperacion_20261113_221457_59c84ccf'
        RequiredDirectories = @('runtime','runtime/bin','runtime/share','runtime/lib/plugin','data','run','logs','tmp','secrets')
    }
}

function Assert-CanitoRecoveryConfigurationText {
    param([string]$Text)
    $section = ''
    $actual = @{}
    foreach ($line in ($Text -split '\r?\n')) {
        $line = $line.Trim()
        if ($line -eq '' -or $line.StartsWith('#') -or $line.StartsWith(';')) { continue }
        if ($line -match '^\[(.+)\]$') {
            if ($section -ne '') { throw 'Secciones múltiples no autorizadas.' }
            $section = $Matches[1]
            if ($section -cne 'mariadbd') { throw 'Grupo no autorizado.' }
            continue
        }
        if ($section -cne 'mariadbd' -or $line -cnotmatch '^([a-z0-9-]+)(?:=(.*))?$') { throw 'Directiva o include no autorizado.' }
        $key = $Matches[1]
        if ($actual.ContainsKey($key)) { throw 'Directiva duplicada.' }
        $actual[$key] = if ($Matches.ContainsKey(2)) { $Matches[2] } else { '' }
    }
    $expected = @{
        'basedir'='D:/canito_mariadb_recuperacion/runtime'; 'plugin-dir'='D:/canito_mariadb_recuperacion/runtime/lib/plugin'
        'datadir'='D:/canito_mariadb_recuperacion/data'; 'port'='3317'; 'bind-address'='127.0.0.1'
        'skip-networking'='0'; 'named-pipe'='OFF'; 'skip-name-resolve'=''; 'socket'='CanitoRecuperacion3317'
        'pid-file'='D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid'; 'log-error'='D:/canito_mariadb_recuperacion/logs/canito-recuperacion.err'
        'tmpdir'='D:/canito_mariadb_recuperacion/tmp'; 'secure-file-priv'='D:/canito_mariadb_recuperacion/tmp'
        'local-infile'='0'; 'skip-symbolic-links'=''; 'skip-log-bin'=''; 'general-log'='0'; 'slow-query-log'='0'
        'skip-slave-start'=''; 'event-scheduler'='OFF'; 'read-only'='1'; 'server-id'='3317'
        'character-set-server'='utf8mb4'; 'collation-server'='utf8mb4_general_ci'
        'sql-mode'='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'
        'innodb-buffer-pool-size'='128M'; 'max-connections'='10'
    }
    if ($actual.Count -ne $expected.Count) { throw 'Conjunto de opciones diferente.' }
    foreach ($key in $expected.Keys) {
        if (-not $actual.ContainsKey($key) -or $actual[$key] -cne $expected[$key]) { throw ('Opción no aprobada: ' + $key) }
    }
}

function Assert-CanitoRecoveryGeneratedIniText {
    param([string]$Text)
    $section = ''
    $base = @()
    $extra = @{ mysqld = @{}; client = @{} }
    foreach ($line in ($Text -split '\r?\n')) {
        $line = $line.Trim()
        if ($line -eq '' -or $line.StartsWith('#') -or $line.StartsWith(';')) { continue }
        if ($line -match '^\[(.+)\]$') {
            $section = $Matches[1]
            if ($section -cnotin @('mariadbd','mysqld','client')) { throw 'Sección generada no autorizada.' }
            if ($section -eq 'mariadbd') { $base += $line }
            continue
        }
        if ($section -eq 'mariadbd') { $base += $line; continue }
        if (-not $extra.ContainsKey($section) -or $line -cnotmatch '^([a-z_-]+)=(.*)$') { throw 'Parámetro generado no autorizado.' }
        $key = $Matches[1].Replace('_','-')
        if ($extra[$section].ContainsKey($key)) { throw 'Parámetro generado duplicado.' }
        $extra[$section][$key] = $Matches[2].Trim('"').Replace('\','/').TrimEnd('/')
    }
    Assert-CanitoRecoveryConfigurationText ($base -join "`n")
    if ($extra.mysqld.Count -ne 2 -or $extra.mysqld.port -cne '3317' -or $extra.mysqld.datadir -ine 'D:/canito_mariadb_recuperacion/data' -or
        -not $extra.client.ContainsKey('port') -or $extra.client.port -cne '3317') { throw 'Destino generado diferente de 3317.' }
    foreach ($key in $extra.client.Keys) {
        if ($key -eq 'port') { continue }
        if ($key -ne 'plugin-dir' -or $extra.client[$key] -ine 'D:/canito_mariadb_recuperacion/runtime/lib/plugin') { throw 'Cliente generado fuera del runtime independiente.' }
    }
}

function Test-CanitoRecoveryRuntimeSource {
    $settings = Get-CanitoRecoverySettings
    $manifest = Get-Content -LiteralPath $settings.RuntimeManifest -Raw | ConvertFrom-Json
    if ($manifest.version -cne '10.11.16' -or $manifest.source -cne 'D:/xampp/mysql' -or $manifest.files.Count -ne 134) { throw 'Manifiesto de runtime no aprobado.' }
    $seen = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
    foreach ($entry in $manifest.files) {
        if ($entry.path -cnotmatch '^(bin|share|lib)/[^:\\]+$' -or $entry.path -match '(^|/)\.\.(/|$)' -or [IO.Path]::GetExtension($entry.path) -iin @('.ini','.cnf') -or -not $seen.Add($entry.path)) { throw 'Ruta no autorizada en runtime.' }
        $file = Get-Item -LiteralPath (Join-Path $manifest.source $entry.path) -ErrorAction Stop
        if ($file.Attributes -band [IO.FileAttributes]::ReparsePoint -or $file.Length -ne $entry.bytes -or (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash -ine $entry.sha256) { throw 'Runtime de origen diferente del aprobado.' }
    }
    foreach ($required in @('bin/mariadbd.exe','bin/mariadb-install-db.exe','bin/server.dll','bin/mariadb.exe','share/english/errmsg.sys','share/charsets/Index.xml')) {
        if (-not $seen.Contains($required)) { throw 'Runtime incompleto.' }
    }
    [pscustomobject]@{ Files = $seen.Count; SHA256 = 'OK'; CopyPerformed = $false }
}

function Assert-CanitoRecoveryHost {
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort 3317 -ErrorAction Stop)
    $ids = @($listeners.OwningProcess | Sort-Object -Unique)
    if ($listeners.Count -ne 1 -or $listeners[0].LocalAddress -cne '127.0.0.1' -or $ids.Count -ne 1) { throw '3317 no escucha exclusivamente en loopback.' }
    $serverProcess = Get-CimInstance Win32_Process -Filter ('ProcessId = ' + $ids[0]) -ErrorAction Stop
    if ($serverProcess.ExecutablePath.Replace('\','/') -ine 'D:/canito_mariadb_recuperacion/runtime/bin/mariadbd.exe') { throw 'Ejecutable de recuperación diferente del independiente.' }
    [pscustomobject]@{ PID = [int]$ids[0]; Executable = $serverProcess.ExecutablePath }
}

function Test-CanitoRecoveryDatabaseName {
    param([string]$Name)
    $Name -ceq (Get-CanitoRecoverySettings).PreservedDatabase -or $Name -cmatch '^farmacia_recuperacion_\d{8}_\d{6}$'
}

function Assert-CanitoRecoverySchemas {
    param([string[]]$Schemas, [string[]]$ExpectedRecoveryDatabases = @())
    $system = @('information_schema','mysql','performance_schema','sys')
    $seen = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
    foreach ($name in $Schemas) {
        if (-not $seen.Add($name) -or ($name -cnotin $system -and -not (Test-CanitoRecoveryDatabaseName $name))) { throw 'Base de datos fuera del ámbito de recuperación.' }
    }
    foreach ($name in $system + $ExpectedRecoveryDatabases) {
        if (-not $seen.Contains($name)) { throw 'Falta una base de datos que debe conservarse.' }
    }
}

function Get-CanitoRecoveryResumePlan {
    param([string[]]$SchemaDirectories, [bool]$Initialized, [bool]$CredentialPresent)
    $settings = Get-CanitoRecoverySettings
    if (-not $Initialized -or -not $CredentialPresent -or $SchemaDirectories -cnotcontains $settings.PreservedDatabase) { throw 'La reanudación exige instancia inicializada, credencial y base conservada; no se reinicializa.' }
    $recovery = @()
    foreach ($name in $SchemaDirectories) {
        if ($name -cin @('mysql','performance_schema','sys')) { continue }
        if (-not (Test-CanitoRecoveryDatabaseName $name)) { throw 'Directorio de base de datos no autorizado.' }
        $recovery += $name
    }
    [pscustomobject]@{ Action='Resume'; DataDirectory=$settings.Root + '/data'; Config=$settings.Config; ExpectedRecoveryDatabases=$recovery; InitializationAllowed=$false; ServerArguments=@('--defaults-file=' + $settings.Config) }
}

function Assert-CanitoRecoveryOriginalUnchanged {
    param([Parameter(Mandatory)][object]$Before, [Parameter(Mandatory)][object]$After)
    foreach ($snapshot in @($Before,$After)) {
        if ([int]$snapshot.PID -le 0 -or $snapshot.Executable.Replace('\','/').ToLowerInvariant() -cne 'd:/xampp/mysql/bin/mysqld.exe' -or [string]::IsNullOrWhiteSpace($snapshot.Created)) { throw 'Identidad original de proceso no válida.' }
    }
    if ($Before.PID -ne $After.PID -or $Before.Created -cne $After.Created -or $Before.Executable -ine $After.Executable) { throw 'Cambió el proceso de 3306 durante el arranque de recuperación.' }
    foreach ($field in @('version','port','server_id','datadir','basedir','pid_file','read_only','db')) {
        if ($Before.Server.$field -cne $After.Server.$field) { throw 'Cambió la identidad de 3306 durante el arranque de recuperación.' }
    }
}

function Get-CanitoRecoveryResumeCommands {
    $operations = Join-Path $script:CanitoRecoveryPreparationDirectory 'canito_recovery_operations.ps1'
    @(
        [pscustomobject]@{ Phase='RESUME_EXISTING_INSTANCE_AFTER_AUTHORIZATION'; Command=('pwsh -NoProfile -File "' + $operations + '" -Action Resume') }
        [pscustomobject]@{ Phase='VERIFY_IDENTITY_AND_PRESERVED_SCHEMAS_AFTER_START'; Command=('pwsh -NoProfile -File "' + $operations + '" -Action Verify') }
    )
}

function Get-CanitoRecoveryFutureCommands {
    # Text only. No Invoke-Expression, process launch, service operation or filesystem mutation.
    @(
        [pscustomobject]@{ Phase='COPY_AFTER_AUTHORIZATION'; Command='Crear árbol privado D:/canito_mariadb_recuperacion y copiar SOLO los 134 archivos del manifiesto, excluyendo todo .ini/.cnf de origen.' }
        [pscustomobject]@{ Phase='VALIDATE_NO_SERVER_START'; Command='D:/canito_mariadb_recuperacion/runtime/bin/mariadbd.exe --defaults-file=D:/canito_mariadb_recuperacion/canito-recovery.ini --verbose --help' }
        [pscustomobject]@{ Phase='INITIALIZE_AFTER_AUTHORIZATION'; Command='D:/canito_mariadb_recuperacion/runtime/bin/mariadb-install-db.exe --datadir=D:/canito_mariadb_recuperacion/data --port=3317 --config=D:/canito_mariadb_recuperacion/canito-recovery.ini' }
        [pscustomobject]@{ Phase='SECURE_OFFLINE_BOOTSTRAP_REQUIRED'; Command='Con red deshabilitada, fijar una clave NUEVA y privada a root@127.0.0.1 mediante STDIN del bootstrap; bloquear cuentas de conexión restantes SOLO en 3317. No imprimir SQL ni verificadores. Este paso aún requiere preparación y autorización específica.' }
        [pscustomobject]@{ Phase='START_AFTER_SECURE_BOOTSTRAP_AND_AUTHORIZATION'; Command='D:/canito_mariadb_recuperacion/runtime/bin/mariadbd.exe --defaults-file=D:/canito_mariadb_recuperacion/canito-recovery.ini --console' }
    )
}
