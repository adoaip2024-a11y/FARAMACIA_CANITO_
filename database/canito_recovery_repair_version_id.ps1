#requires -Version 7.4
param([Alias('LibraryOnly')][switch]$RepairLibraryOnly)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
$script:RepairProject = 'D:\xampp\htdocs\farmacia'
$script:RepairRoot = 'D:\canito_mariadb_recuperacion'
. (Join-Path $PSScriptRoot 'canito_recovery_operations.ps1') -LibraryOnly
$script:RepairModule = Get-Module CanitoRecoveryOperations

function Get-RecoveryVersionIdUpdateSql {
    return "UPDATE mysql.global_priv SET Priv=JSON_SET(Priv,'$.version_id',101116) WHERE BINARY User=BINARY 'root' AND BINARY Host=BINARY '127.0.0.1' AND COALESCE(JSON_VALUE(Priv,'$.version_id'),0)=0 LIMIT 1;"
}

function Get-RecoveryVersionIdBootstrapArguments {
    return @(('--defaults-file=' + (Join-Path $script:RepairRoot 'canito-recovery.ini')),'--bootstrap','--skip-networking','--skip-log-bin','--innodb-stats-auto-recalc=0','--console')
}

function Invoke-RepairModule {
    param([scriptblock]$Code,[object[]]$Parameters = @())
    & $script:RepairModule $Code @Parameters
}

function New-RepairDirectory {
    param([string]$Path)
    Invoke-RepairModule { param($p) New-RecoveryDirectory $p } @($Path)
}

function Write-RepairFile {
    param([string]$Path,[string]$Content)
    Invoke-RepairModule { param($p,$c) Write-RecoveryFile $p $c } @($Path,$Content)
}

function Get-RepairOtherProcesses {
    $result = @()
    foreach ($entry in @(@{Port=3306;PID=7008;Exe='D:\xampp\mysql\bin\mysqld.exe'},@{Port=3316;PID=6960;Exe='D:\canito_mariadb_ensayo\runtime\bin\mariadbd.exe'})) {
        $listeners = @(Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ $entry.Port)
        if (@($listeners.OwningProcess | Sort-Object -Unique).Count -ne 1 -or $listeners[0].OwningProcess -ne $entry.PID) { throw 'Cambió una instancia protegida.' }
        $process = Get-CimInstance Win32_Process -Filter ('ProcessId = ' + $entry.PID)
        if ($process.ExecutablePath -ine $entry.Exe) { throw 'Ejecutable protegido diferente.' }
        $result += [pscustomobject]@{Port=$entry.Port;PID=$entry.PID;Exe=$process.ExecutablePath;Created=$process.CreationDate.ToString('o')}
    }
    return $result
}

function Assert-RepairOffline {
    if (Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ 3317) { throw '3317 sigue escuchando.' }
    foreach ($process in Get-CimInstance Win32_Process -Filter "Name = 'mariadbd.exe'") {
        if ($process.ExecutablePath -ieq ($script:RepairRoot + '\runtime\bin\mariadbd.exe')) { throw 'Sigue activo un proceso de recuperación.' }
    }
}

function Copy-RepairTreeVerified {
    param([string]$Source,[string]$Destination)
    $null = Assert-RecoveryPath $Source
    $null = Assert-RecoveryPath $Destination
    New-RepairDirectory $Destination
    foreach ($folder in Get-ChildItem -LiteralPath $Source -Directory -Recurse -Force | Sort-Object { $_.FullName.Length }) {
        $relative = [IO.Path]::GetRelativePath($Source,$folder.FullName)
        New-RepairDirectory (Join-Path $Destination $relative)
    }
    $files = @()
    foreach ($file in Get-ChildItem -LiteralPath $Source -File -Recurse -Force) {
        $null = Assert-RecoveryPath $file.FullName
        $relative = [IO.Path]::GetRelativePath($Source,$file.FullName)
        $target = Join-Path $Destination $relative
        if (Test-Path -LiteralPath $target) { throw 'Destino de copia ya existente.' }
        $hash = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash
        Copy-Item -LiteralPath $file.FullName -Destination $target -ErrorAction Stop
        if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash -cne $hash -or (Get-Item -LiteralPath $target).Length -ne $file.Length -or (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash -cne $hash) { throw 'La copia fría no coincide.' }
        $files += [pscustomobject]@{Path=$relative;Bytes=$file.Length;SHA256=$hash}
    }
    return $files
}

function ConvertTo-RepairSqlPath {
    param([string]$Path)
    $absolute = Assert-RecoveryPath $Path
    if ($absolute.Contains("'")) { throw 'Ruta no representable en SQL.' }
    return $absolute.Replace('\','/')
}

function Get-RepairMetadataSql {
    param([string]$Directory,[string]$KeyHex)
    $tables = ConvertTo-RepairSqlPath (Join-Path $Directory 'tables.jsonl')
    $accounts = ConvertTo-RepairSqlPath (Join-Path $Directory 'accounts.aes')
    return @"
SET SESSION time_zone='+00:00';
SET SESSION group_concat_max_len=16777216;
SELECT JSON_OBJECT('db',t.TABLE_SCHEMA,'table',t.TABLE_NAME,'engine',t.ENGINE,'columns',(SELECT JSON_ARRAYAGG(c.COLUMN_NAME ORDER BY c.ORDINAL_POSITION) FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME)) INTO OUTFILE '$tables' FIELDS TERMINATED BY '' ESCAPED BY '' LINES TERMINATED BY '\n' FROM information_schema.TABLES t WHERE t.TABLE_SCHEMA IN ('mysql','sys') AND t.TABLE_TYPE='BASE TABLE' ORDER BY t.TABLE_SCHEMA,t.TABLE_NAME;
SELECT AES_ENCRYPT(JSON_ARRAYAGG(JSON_OBJECT('Host',Host,'User',User,'PrivHex',HEX(Priv)) ORDER BY Host,User),UNHEX('$KeyHex')) INTO DUMPFILE '$accounts' FROM mysql.global_priv;
"@
}

function Read-RepairAccounts {
    param([string]$File,[byte[]]$Key)
    $aes = [Security.Cryptography.Aes]::Create()
    $aes.Key=$Key; $aes.Mode=[Security.Cryptography.CipherMode]::ECB; $aes.Padding=[Security.Cryptography.PaddingMode]::PKCS7
    try {
        $cipher = [IO.File]::ReadAllBytes($File)
        $decryptor = $aes.CreateDecryptor()
        try { $plain = $decryptor.TransformFinalBlock($cipher,0,$cipher.Length) } finally { $decryptor.Dispose() }
        try { return [Text.Encoding]::UTF8.GetString($plain) } finally { [Array]::Clear($plain,0,$plain.Length) }
    } finally { $aes.Dispose() }
}

function Get-RepairFingerprintSql {
    param([object[]]$Tables,[string]$Directory)
    $builder = [Text.StringBuilder]::new()
    foreach ($table in $Tables) {
        if ($table.db -cnotin @('mysql','sys') -or $table.table -cnotmatch '^[a-zA-Z0-9_]+$') { throw 'Tabla interna fuera de alcance.' }
        $expressions = @()
        $columns = if ($table.columns -is [string]) { @($table.columns | ConvertFrom-Json) } else { @($table.columns) }
        foreach ($column in $columns) {
            if ($column -cnotmatch '^[a-zA-Z0-9_]+$') { throw 'Columna interna fuera de alcance.' }
            $expressions += 'HEX(CAST(`' + $column + '` AS BINARY))'
        }
        $where = if ($table.db -ceq 'mysql' -and $table.table -ceq 'global_priv') { " WHERE NOT(BINARY User=BINARY 'root' AND BINARY Host=BINARY '127.0.0.1')" } else { '' }
        $path = ConvertTo-RepairSqlPath (Join-Path $Directory ($table.db + '.' + $table.table + '.rows'))
        $null = $builder.Append('SELECT SHA2(CAST(JSON_ARRAY(' + ($expressions -join ',') + ") AS BINARY),256) INTO OUTFILE '$path' FIELDS TERMINATED BY '' ESCAPED BY '' LINES TERMINATED BY '\n' FROM ``" + $table.db + '`.`' + $table.table + '`' + $where + " ORDER BY 1;`n")
    }
    return $builder.ToString()
}

function Wait-RepairMarker {
    param([Diagnostics.Process]$Process,[string]$Path)
    $timer = [Diagnostics.Stopwatch]::StartNew()
    while ($timer.Elapsed.TotalSeconds -lt 45) {
        if ($Process.HasExited) { throw ('Bootstrap terminó antes de completar la fase, código ' + $Process.ExitCode) }
        if ((Test-Path -LiteralPath $Path) -and (Get-Item -LiteralPath $Path).Length -eq 2) { return }
        [Threading.Thread]::Sleep(100)
    }
    throw 'No llegó confirmación del bootstrap; no se forzará ni reintentará.'
}

function Send-RepairSql {
    param([Diagnostics.Process]$Process,[string]$Sql,[string]$Marker)
    $path = ConvertTo-RepairSqlPath $Marker
    $Process.StandardInput.Write($Sql + "`nSELECT 'OK' INTO DUMPFILE '$path';`n")
    $Process.StandardInput.Flush()
    Wait-RepairMarker $Process $Marker
    if ([IO.File]::ReadAllText($Marker) -cne 'OK') { throw 'Confirmación de bootstrap inválida.' }
}

function Compare-RepairAccounts {
    param([string]$Before,[string]$After = '')
    $payload = @{before=$Before}
    if ($After -ne '') { $payload.after=$After }
    $inputJson = $payload | ConvertTo-Json -Compress
    $result = Invoke-RepairModule { param($a,$i) Invoke-RecoveryNative ('compare_' + [guid]::NewGuid().ToString('N')) 'D:\xampp\php\php.exe' $a $i } @(@('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0','-d','log_errors=0','-d','html_errors=0',(Join-Path $script:RepairProject 'database/canito_recovery_version_id.php')),$inputJson)
    return ($result.Output | ConvertFrom-Json)
}

function Invoke-RecoveryVersionIdRepair {
    $phase = 'IDENTITY'
    $offline = $null
    $repair = $null
    try {
        Invoke-RepairModule { Assert-RecoveryProtectedFiles; Assert-RecoveryTreeAcl; Assert-RecoveryRuntime; Assert-CanitoRecoveryConfigurationText ([IO.File]::ReadAllText('D:\canito_mariadb_recuperacion\canito-recovery.ini')) }
        $others = @(Get-RepairOtherProcesses)
        $hostIdentity = Invoke-RepairModule { Assert-CanitoRecoveryHost }
        if ($hostIdentity.PID -ne 15436 -or [int]([IO.File]::ReadAllText((Join-Path $script:RepairRoot 'run/canito-recuperacion.pid')).Trim()) -ne $hostIdentity.PID) { throw 'PID de 3317 distinto del investigado.' }
        $credential = Invoke-RepairModule { Read-RecoveryCredential }
        $php = @'
try{$c=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);$p=new PDO('mysql:host=127.0.0.1;port=3317;charset=utf8mb4','root',$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);unset($c);$r=$p->query('SELECT VERSION() AS version,@@port AS port,@@server_id AS server_id,@@datadir AS datadir,@@basedir AS basedir,@@plugin_dir AS plugin_dir,@@read_only AS read_only,CURRENT_USER() AS account')->fetch(PDO::FETCH_ASSOC);$n=static fn($v)=>strtolower(rtrim(str_replace(chr(92),'/',$v),'/'));if($r['version']!=='10.11.16-MariaDB'||(int)$r['port']!==3317||(int)$r['server_id']!==3317||(int)$r['read_only']!==1||$r['account']!=='root@127.0.0.1'||$n($r['datadir'])!=='d:/canito_mariadb_recuperacion/data'||$n($r['basedir'])!=='d:/canito_mariadb_recuperacion/runtime'||$n($r['plugin_dir'])!=='d:/canito_mariadb_recuperacion/runtime/lib/plugin'){throw new RuntimeException();}echo json_encode($r,JSON_THROW_ON_ERROR);}catch(Throwable){fwrite(STDERR,'REPAIR_TARGET_REJECTED');exit(1);}
'@
        $identity = Invoke-RepairModule { param($a,$i) Invoke-RecoveryNative ('repair_identity_' + [guid]::NewGuid().ToString('N')) 'D:\xampp\php\php.exe' $a $i } @(@('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','log_errors=0','-r',$php),($credential | ConvertTo-Json -Compress))
        $credential=$null
        $identity = $identity.Output | ConvertFrom-Json
        $id = (Get-Date -Format 'yyyyMMdd_HHmmss') + '_' + [guid]::NewGuid().ToString('N')
        $repair = Join-Path $script:RepairRoot ('run/repair_version_id_' + $id)
        New-RepairDirectory $repair
        Write-RepairFile (Join-Path $repair 'identity-before.json') ($identity | ConvertTo-Json -Depth 8)
        $phase='CLEAN_SHUTDOWN_3317'
        $event = [Threading.EventWaitHandleAcl]::OpenExisting(('MySQLShutdown' + $hostIdentity.PID),[Security.AccessControl.EventWaitHandleRights]::Modify)
        try {
            $current = Invoke-RepairModule { Assert-CanitoRecoveryHost }
            if ($current.PID -ne $hostIdentity.PID) { throw 'Cambió el proceso antes de apagar.' }
            if (-not $event.Set()) { throw 'No se confirmó la señal exclusiva de apagado.' }
        } finally { $event.Dispose() }
        $process = Get-Process -Id $hostIdentity.PID -ErrorAction SilentlyContinue
        if ($process -and -not $process.WaitForExit(60000)) { throw '3317 no terminó limpiamente; no se forzará.' }
        Assert-RepairOffline
        $log = [IO.File]::ReadAllText((Join-Path $script:RepairRoot 'logs/canito-recuperacion.err'))
        if ($log -notmatch '(?i)Shutdown complete') { throw 'No se acredita cierre limpio.' }
        if ((@(Get-RepairOtherProcesses) | ConvertTo-Json -Compress) -cne ($others | ConvertTo-Json -Compress)) { throw 'Cambió una instancia protegida.' }
        $phase='VERIFIED_COLD_BACKUP'
        $files = @(Copy-RepairTreeVerified (Join-Path $script:RepairRoot 'data') (Join-Path $repair 'data'))
        Copy-Item -LiteralPath (Join-Path $script:RepairRoot 'canito-recovery.ini') -Destination (Join-Path $repair 'canito-recovery.ini')
        Copy-Item -LiteralPath (Join-Path $script:RepairRoot 'secrets/root.dpapi') -Destination (Join-Path $repair 'root.dpapi')
        $credentialHash = (Get-FileHash -LiteralPath (Join-Path $script:RepairRoot 'secrets/root.dpapi') -Algorithm SHA256).Hash
        if ((Get-FileHash -LiteralPath (Join-Path $repair 'root.dpapi') -Algorithm SHA256).Hash -cne $credentialHash -or (Get-FileHash -LiteralPath (Join-Path $repair 'canito-recovery.ini') -Algorithm SHA256).Hash -cne (Get-FileHash -LiteralPath (Join-Path $script:RepairRoot 'canito-recovery.ini') -Algorithm SHA256).Hash) { throw 'Metadatos de recuperación no conservados.' }
        Write-RepairFile (Join-Path $repair 'cold-backup.sha256.json') ($files | ConvertTo-Json -Depth 6)
        $work = Join-Path $script:RepairRoot ('tmp/repair_version_id_' + $id)
        New-RepairDirectory $work
        $before = Join-Path $work 'before'; $after = Join-Path $work 'after'
        New-RepairDirectory $before; New-RepairDirectory $after
        $key = [Security.Cryptography.RandomNumberGenerator]::GetBytes(16)
        $keyHex = [Convert]::ToHexString($key)
        $keyDpapi = [Security.Cryptography.ProtectedData]::Protect($key,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)
        Write-RepairFile (Join-Path $repair 'metadata-key.dpapi') ([Convert]::ToBase64String($keyDpapi))
        $phase='OFFLINE_METADATA_BEFORE'
        Assert-RepairOffline
        Invoke-RepairModule { Assert-CanitoRecoveryConfigurationText ([IO.File]::ReadAllText('D:\canito_mariadb_recuperacion\canito-recovery.ini')) }
        $info = New-RecoveryProcessInfo (Join-Path $script:RepairRoot 'runtime/bin/mariadbd.exe') (Get-RecoveryVersionIdBootstrapArguments)
        $offline = [Diagnostics.Process]::new(); $offline.StartInfo=$info
        $null = $offline.Start()
        $stdout = $offline.StandardOutput.ReadToEndAsync(); $stderr = $offline.StandardError.ReadToEndAsync()
        Send-RepairSql $offline (Get-RepairMetadataSql $before $keyHex) (Join-Path $before 'metadata.ready')
        $beforeJson = Read-RepairAccounts (Join-Path $before 'accounts.aes') $key
        $null = Compare-RepairAccounts $beforeJson
        Copy-Item -LiteralPath (Join-Path $before 'accounts.aes') -Destination (Join-Path $repair 'accounts-before.aes')
        if ((Get-FileHash -LiteralPath (Join-Path $before 'accounts.aes')).Hash -cne (Get-FileHash -LiteralPath (Join-Path $repair 'accounts-before.aes')).Hash) { throw 'La copia cifrada de metadatos no coincide.' }
        $tables = @(Get-Content -LiteralPath (Join-Path $before 'tables.jsonl') | ForEach-Object { $_ | ConvertFrom-Json })
        if ($tables.Count -lt 20) { throw 'Inventario interno incompleto.' }
        Send-RepairSql $offline (Get-RepairFingerprintSql $tables $before) (Join-Path $before 'data.ready')
        $phase='ROOT_VERSION_ID_ONLY'
        if (Get-NetTCPConnection -State Listen | Where-Object { $_.LocalPort -eq 3317 -or $_.OwningProcess -eq $offline.Id }) { throw 'El bootstrap no está aislado de la red.' }
        if ((Get-FileHash -LiteralPath (Join-Path $script:RepairRoot 'canito-recovery.ini')).Hash -cne (Get-FileHash -LiteralPath (Join-Path $repair 'canito-recovery.ini')).Hash) { throw 'Cambió la configuración durante la reparación.' }
        $rows = ConvertTo-RepairSqlPath (Join-Path $work 'affected.rows')
        Send-RepairSql $offline ((Get-RecoveryVersionIdUpdateSql) + "`nSELECT ROW_COUNT() INTO DUMPFILE '$rows';") (Join-Path $work 'update.ready')
        if ([IO.File]::ReadAllText((Join-Path $work 'affected.rows')) -cne '1') { throw 'El UPDATE no afectó exactamente una fila.' }
        $phase='OFFLINE_METADATA_AFTER'
        Send-RepairSql $offline (Get-RepairMetadataSql $after $keyHex) (Join-Path $after 'metadata.ready')
        Send-RepairSql $offline (Get-RepairFingerprintSql $tables $after) (Join-Path $after 'data.ready')
        $afterJson = Read-RepairAccounts (Join-Path $after 'accounts.aes') $key
        $comparison = Compare-RepairAccounts $beforeJson $afterJson
        if ((Get-FileHash -LiteralPath (Join-Path $before 'tables.jsonl')).Hash -cne (Get-FileHash -LiteralPath (Join-Path $after 'tables.jsonl')).Hash) { throw 'Cambió estructura interna.' }
        $fingerprints = @()
        foreach ($table in $tables) {
            $name = $table.db + '.' + $table.table + '.rows'
            $hash = (Get-FileHash -LiteralPath (Join-Path $before $name) -Algorithm SHA256).Hash
            if ($hash -cne (Get-FileHash -LiteralPath (Join-Path $after $name) -Algorithm SHA256).Hash) { throw 'Cambió otra fila de una tabla interna.' }
            $fingerprints += [pscustomobject]@{Table=($table.db + '.' + $table.table);SHA256=$hash}
        }
        $offline.StandardInput.Close()
        if (-not $offline.WaitForExit(60000) -or $offline.ExitCode -ne 0) { throw 'Bootstrap no terminó correctamente.' }
        Invoke-RepairModule { param($n,$c) Save-RecoveryDiagnostic $n $c } @(('repair_' + $id + '.stdout'),$stdout.GetAwaiter().GetResult())
        $diagnostic = $stderr.GetAwaiter().GetResult()
        Invoke-RepairModule { param($n,$c) Save-RecoveryDiagnostic $n $c } @(('repair_' + $id + '.stderr'),$diagnostic)
        if ($diagnostic -match '(?im)\[ERROR\]') { throw 'El bootstrap registró un error.' }
        if ((Get-FileHash -LiteralPath (Join-Path $script:RepairRoot 'secrets/root.dpapi') -Algorithm SHA256).Hash -cne $credentialHash) { throw 'Cambió la credencial DPAPI.' }
        Assert-RepairOffline
        if ((@(Get-RepairOtherProcesses) | ConvertTo-Json -Compress) -cne ($others | ConvertTo-Json -Compress)) { throw 'Cambió otra instancia.' }
        Write-RepairFile (Join-Path $repair 'logical-data.sha256.json') ($fingerprints | ConvertTo-Json -Depth 6)
        $result = [ordered]@{Status='REPAIRED_OFFLINE_NOT_STARTED';RepairDirectory=$repair;ColdBackupFiles=$files.Count;InternalTables=$tables.Count;AffectedRows=1;Comparison=$comparison;DPAPICredentialUnchanged=$true;OtherInstancesUnchanged=$true;VerifiedAt=(Get-Date).ToString('o')}
        Write-RepairFile (Join-Path $repair 'result.json') ($result | ConvertTo-Json -Depth 10)
        $result | ConvertTo-Json -Depth 10 -Compress
    } catch {
        if ($offline -and -not $offline.HasExited) { $offline.StandardInput.Close() }
        if ($repair) { Invoke-RepairModule { param($n,$c) Save-RecoveryDiagnostic $n $c } @(('repair_failure_' + [guid]::NewGuid().ToString('N')),$_.ToString()) }
        [pscustomobject]@{Status='STOPPED';Phase=$phase;Reason=$_.Exception.Message;RepairDirectory=$repair;NoAutomaticRetry=$true} | ConvertTo-Json -Compress
        exit 1
    } finally { if ($offline) { $offline.Dispose() } }
}

if (-not $RepairLibraryOnly) { Invoke-RecoveryVersionIdRepair }
