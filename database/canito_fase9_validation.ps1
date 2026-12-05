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
$database='farmacia_recuperacion_'+[DateTimeOffset]::UtcNow.ToOffset([TimeSpan]::FromHours(-4)).ToString('yyyyMMdd_HHmmss')
$nonce=[guid]::NewGuid().ToString('N')
Add-Type -AssemblyName System.Windows.Forms
$dialog=[Windows.Forms.Form]::new()
$dialog.Text='Farmacia Canito: comprobación privada en 3317'
$dialog.Width=560;$dialog.Height=230;$dialog.StartPosition='CenterScreen';$dialog.TopMost=$true
$label=[Windows.Forms.Label]::new();$label.Left=20;$label.Top=20;$label.Width=500;$label.Height=65
$label.Text='Introduce la contraseña ACTUAL del administrador (id_usuario=1). Solo se comprobará en la nueva copia desechable de 3317. No se guarda ni se cambia la contraseña.'
$field=[Windows.Forms.TextBox]::new();$field.Left=20;$field.Top=95;$field.Width=500;$field.UseSystemPasswordChar=$true;$field.MaxLength=4096
$ok=[Windows.Forms.Button]::new();$ok.Left=320;$ok.Top=135;$ok.Width=95;$ok.Text='Verificar';$ok.DialogResult=[Windows.Forms.DialogResult]::OK
$cancel=[Windows.Forms.Button]::new();$cancel.Left=425;$cancel.Top=135;$cancel.Width=95;$cancel.Text='Cancelar';$cancel.DialogResult=[Windows.Forms.DialogResult]::Cancel
$dialog.Controls.AddRange(@($label,$field,$ok,$cancel));$dialog.AcceptButton=$ok;$dialog.CancelButton=$cancel
try{
 if($dialog.ShowDialog() -ne [Windows.Forms.DialogResult]::OK -or $field.Text.Length -eq 0){throw 'Verificación cancelada antes de crear la base desechable.'}
 $adminPassword=$field.Text
}finally{$field.Clear();$dialog.Dispose()}
$payload=[ordered]@{host='127.0.0.1';port=3317;database=$database;username=$credential.username;password=$credential.password;nonce=$nonce;expected_pid=[int]$serverBefore.PID;admin_password=$adminPassword} | ConvertTo-Json -Compress
$adminPassword=$null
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
 [pscustomobject]@{Stage='STARTING_ISOLATED_PHASE9';Database=$database;Port=3317;PID3317=$serverBefore.PID;HTTP503=[int]$maintenance.StatusCode;ProtectedFiles=$protected.Count} | ConvertTo-Json -Compress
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
