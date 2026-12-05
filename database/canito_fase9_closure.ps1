#requires -Version 7.4
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
. 'D:\xampp\htdocs\farmacia\database\canito_recovery_operations.ps1' -LibraryOnly
$module=Get-Module CanitoRecoveryOperations
$serverBefore=& $module {Assert-CanitoRecoveryHost}
$originalBefore=& $module {Read-RecoveryOriginalIdentity}
$project='D:\xampp\htdocs\farmacia'
$protected=@(Get-Content -LiteralPath (Join-Path $project 'output\fase9_protegidos_antes.json') -Raw | ConvertFrom-Json)
foreach($item in $protected){
 if((Get-FileHash -LiteralPath $item.Path -Algorithm SHA256).Hash.ToLowerInvariant() -cne $item.SHA256){throw ('Cambió un archivo protegido: '+$item.Path)}
}
$sourcePaths=@(Get-ChildItem -LiteralPath (Join-Path $project 'app'),(Join-Path $project 'tests'),(Join-Path $project 'routes'),(Join-Path $project 'resources\views'),(Join-Path $project 'resources\js'),(Join-Path $project 'database\factories'),(Join-Path $project 'database\seeders') -File -Recurse | ForEach-Object FullName)
$sourcePaths+=@(Join-Path $project 'database\canito_fase9_persistence.php'; Join-Path $project 'database\canito_fase9_concurrency.ps1')
$sourcePaths+=@($protected.Path)
$sourcePaths=@($sourcePaths | Sort-Object -Unique)
$hashes=@{}
foreach($file in $sourcePaths){$hashes[$file]=(Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash}
$maintenance=Invoke-WebRequest -Uri 'http://127.0.0.1/farmacia/public/' -TimeoutSec 10 -SkipHttpErrorCheck
if([int]$maintenance.StatusCode -ne 503){throw 'Se requiere HTTP 503. No se cambia la configuración.'}
$credential=& $module {Read-RecoveryCredential}
& $module {param($value) $target=Get-RecoverySqlTarget;Assert-RecoverySqlTarget $value.host $value.port $target.Database $value.username} $credential
$database='farmacia_recuperacion_20261203_223608'
$prior=Get-Content -LiteralPath 'D:/xampp/htdocs/farmacia/output/fase9_persistencia_farmacia_recuperacion_20261203_223608.json' -Raw | ConvertFrom-Json
$paths=($prior.pages.path -join ' ')
if($paths -cnotmatch 'F9-([a-f0-9]{32})-'){throw 'No se encontró el identificador de pruebas original'}
$nonce=$Matches[1]
$payload=[ordered]@{host='127.0.0.1';port=3317;database=$database;username=$credential.username;password=$credential.password;nonce=$nonce;expected_pid=[int]$serverBefore.PID;closure_report='D:/xampp/htdocs/farmacia/output/fase9_persistencia_farmacia_recuperacion_20261203_223608.json'} | ConvertTo-Json -Compress
$info=[Diagnostics.ProcessStartInfo]::new()
$info.FileName='D:\xampp\php\php.exe'
$info.UseShellExecute=$false
$info.CreateNoWindow=$true
$info.WorkingDirectory=$project
$info.RedirectStandardInput=$true
$info.RedirectStandardOutput=$true
$info.RedirectStandardError=$true
$info.StandardInputEncoding=[Text.UTF8Encoding]::new($false)
foreach($arg in @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0','-d','log_errors=0','D:\xampp\htdocs\farmacia\database\canito_fase9_persistence.php')){$info.ArgumentList.Add($arg)}
foreach($key in @('MYSQL_PWD','MYSQL_HOME','MYSQL_GROUP_SUFFIX','MARIADB_GROUP_SUFFIX','MYSQL_TEST_LOGIN_FILE','PHPRC','PHP_INI_SCAN_DIR')){$null=$info.Environment.Remove($key)}
$process=[Diagnostics.Process]::new()
$process.StartInfo=$info
try{
 [pscustomobject]@{Stage='CLOSING_READ_ONLY_PHASE9';Database=$database;Port=3317;PID3317=$serverBefore.PID;HTTP503=[int]$maintenance.StatusCode;ProtectedFiles=$protected.Count} | ConvertTo-Json -Compress
 $null=$process.Start()
 $outputTask=$process.StandardOutput.ReadToEndAsync()
 $errorTask=$process.StandardError.ReadToEndAsync()
 $process.StandardInput.WriteLine($payload)
 $process.StandardInput.Close()
 $credential=$null
 $payload=$null
 $timer=[Diagnostics.Stopwatch]::StartNew()
 while(-not $process.WaitForExit(1000)){if($timer.Elapsed.TotalSeconds -gt 240){throw 'Tiempo agotado. No se reintenta ni se repara automáticamente.'}}
 $output=$outputTask.GetAwaiter().GetResult()
 $diagnostic=$errorTask.GetAwaiter().GetResult()
 if($diagnostic.Trim()){
  & $module {param($name,$content) Save-RecoveryDiagnostic $name $content} ('fase9-persistencia-'+$nonce) $diagnostic
 }
 $serverAfter=& $module {Assert-CanitoRecoveryHost}
 if($serverAfter.PID -ne $serverBefore.PID -or $serverAfter.Executable -ine $serverBefore.Executable){throw 'Cambió la identidad de 3317.'}
 $originalAfter=& $module {Read-RecoveryOriginalIdentity}
 & $module {param($before,$after) Assert-RecoveryOriginalProcessUnchanged $before $after} $originalBefore $originalAfter
 foreach($file in $sourcePaths){if((Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -cne $hashes[$file]){throw 'Cambió un archivo protegido o código validado durante la ejecución.'}}
 $afterHttp=Invoke-WebRequest -Uri 'http://127.0.0.1/farmacia/public/' -TimeoutSec 10 -SkipHttpErrorCheck
 if([int]$afterHttp.StatusCode -ne 503){throw 'Producción ya no responde HTTP 503.'}
 $result=$output | ConvertFrom-Json
 if($result.report){
  if((Get-FileHash -LiteralPath $result.report -Algorithm SHA256).Hash.ToLowerInvariant() -cne $result.sha256){throw 'SHA-256 del informe incorrecto.'}
 }
 $output
 [pscustomobject]@{ProcessExitCode=$process.ExitCode;PID3317=$serverAfter.PID;Original3306ProcessUnchanged=$true;ProtectedFilesUnchanged=$true;HTTP503=[int]$afterHttp.StatusCode;SQL3306=$false;DiagnosticsDPAPI=[bool]$diagnostic.Trim()} | ConvertTo-Json -Compress
 if($process.ExitCode -ne 0 -or $result.status -cne 'PASSED'){throw 'Validación detenida. Se conserva la base y la evidencia; sin reparaciones ni reintentos.'}
}finally{
 $credential=$null
 $payload=$null
 $process.Dispose()
}
