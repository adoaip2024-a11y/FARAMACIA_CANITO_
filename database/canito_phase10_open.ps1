#requires -Version 7.4
param([switch]$Open)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
if (-not $Open) { throw 'Se requiere -Open y la autorización de puesta en marcha de fase 10.' }
$project = 'D:\xampp\htdocs\farmacia'
$directory = 'D:\respaldos_canito\produccion\activacion_fase10_20261204_091550_58e899e8'
. (Join-Path $project 'database/canito_production_operations.ps1')
$null = Assert-CanitoProductionHost
Assert-CanitoPrivateDirectory $directory
$proof = Get-Content -LiteralPath (Join-Path $directory 'backup-restaurado-verificado.json') -Raw | ConvertFrom-Json
if ($proof.restore_verified -ne $true -or (Get-FileHash -LiteralPath $proof.backup_file -Algorithm SHA256).Hash -ine $proof.backup_sha256) { throw 'Falta el respaldo restaurado y verificado.' }
$permissions = Get-Content -LiteralPath (Join-Path $directory 'application-grants-restored.json') -Raw | ConvertFrom-Json
if ($permissions.status -cne 'ORIGINAL_DML_RESTORED') { throw 'Permisos originales sin comprobar.' }
if (@(Get-NetTCPConnection -State Listen | Where-Object LocalPort -EQ 8000).Count -ne 0) { throw '8000 debe permanecer cerrado.' }
$gate = 'D:\respaldos_canito\produccion\farmacia.closed'
$preservedGate = Join-Path $directory 'http-gate.before-opening'
if (-not (Test-Path -LiteralPath $gate) -or (Test-Path -LiteralPath $preservedGate)) { throw 'Estado de barrera inesperado; no se sobrescribe.' }
$beforeHttp = Invoke-CanitoPhase10HttpProbe -TimeoutSeconds 10
Assert-CanitoPhase10HttpProbe -Probe $beforeHttp -ExpectedStatus 503
Write-CanitoNewFile (Join-Path $directory ('http-before_' + $beforeHttp.RequestId + '.json')) ($beforeHttp | ConvertTo-Json)
Assert-CanitoPrivateFile 'D:\respaldos_canito\produccion\secretos\config.production.php'

Add-Type -AssemblyName System.Windows.Forms
$dialog = [Windows.Forms.Form]::new()
$dialog.Text = 'Farmacia Canito: apertura de producción'
$dialog.Width = 580; $dialog.Height = 240; $dialog.StartPosition = 'CenterScreen'; $dialog.TopMost = $true
$label = [Windows.Forms.Label]::new(); $label.Left = 20; $label.Top = 18; $label.Width = 530; $label.Height = 72
$label.Text = 'Introduce la contraseña ACTUAL del administrador (id_usuario=1). Se comprobará antes de retirar el mantenimiento y después mediante Apache. No se guarda ni se modifica la contraseña.'
$field = [Windows.Forms.TextBox]::new(); $field.Left = 20; $field.Top = 98; $field.Width = 520; $field.UseSystemPasswordChar = $true; $field.MaxLength = 4096
$ok = [Windows.Forms.Button]::new(); $ok.Left = 320; $ok.Top = 145; $ok.Width = 100; $ok.Text = 'Verificar'; $ok.DialogResult = [Windows.Forms.DialogResult]::OK
$cancel = [Windows.Forms.Button]::new(); $cancel.Left = 435; $cancel.Top = 145; $cancel.Width = 100; $cancel.Text = 'Cancelar'; $cancel.DialogResult = [Windows.Forms.DialogResult]::Cancel
$dialog.Controls.AddRange(@($label,$field,$ok,$cancel)); $dialog.AcceptButton = $ok; $dialog.CancelButton = $cancel
try {
    if ($dialog.ShowDialog() -ne [Windows.Forms.DialogResult]::OK -or $field.Text.Length -eq 0) { throw 'Verificación cancelada; mantenimiento conservado.' }
    $payload = @{ password = $field.Text } | ConvertTo-Json -Compress
} finally { $field.Clear(); $dialog.Dispose() }

$info = [Diagnostics.ProcessStartInfo]::new()
$info.FileName = 'D:\xampp\php\php.exe'; $info.WorkingDirectory = $project
$info.UseShellExecute = $false; $info.CreateNoWindow = $true
$info.RedirectStandardInput = $true; $info.RedirectStandardOutput = $true; $info.RedirectStandardError = $true
$info.StandardInputEncoding = [Text.UTF8Encoding]::new($false)
foreach ($key in @('CANITO_EXECUTION_MODE','MYSQL_PWD','APP_CONFIG_CACHE','APP_ENV','DB_CONNECTION','DB_DATABASE','DB_URL','PHPRC','PHP_INI_SCAN_DIR')) { $null = $info.Environment.Remove($key) }
foreach ($argument in @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0','-d','log_errors=0','-d','html_errors=0','database/canito_phase10_http.php')) { $info.ArgumentList.Add($argument) }
$process = [Diagnostics.Process]::new(); $process.StartInfo = $info
$opened = $false
try {
    $null = $process.Start()
    $errors = $process.StandardError.ReadToEndAsync()
    $process.StandardInput.WriteLine($payload); $payload = $null
    $readyTask = $process.StandardOutput.ReadLineAsync()
    if (-not $readyTask.Wait(30000) -or $readyTask.Result -cne 'ADMIN_PASSWORD_VERIFIED') { throw 'No se confirmó la contraseña actual. Mantenimiento conservado.' }
    $output = $process.StandardOutput.ReadToEndAsync()
    $null = Invoke-CanitoPrivateProcess 'D:\xampp\php\php.exe' @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','log_errors=0','artisan','up','--no-interaction') '' (Join-Path $directory 'artisan-up.out')
    if (Test-Path -LiteralPath (Join-Path $project 'storage/framework/down')) { throw 'Laravel sigue en mantenimiento.' }
    Move-Item -LiteralPath $gate -Destination $preservedGate
    $opened = $true
    $afterHttp = Invoke-CanitoPhase10HttpProbe -TimeoutSeconds 15
    Write-CanitoNewFile (Join-Path $directory ('http-after_' + $afterHttp.RequestId + '.json')) ($afterHttp | ConvertTo-Json)
    Assert-CanitoPhase10HttpProbe -Probe $afterHttp -ExpectedStatus 200
    $process.StandardInput.WriteLine('OPENING_VERIFIED'); $process.StandardInput.Close()
    if (-not $process.WaitForExit(180000)) { throw 'Tiempo agotado en comprobación HTTP; no se reintenta.' }
    $stdout = $output.GetAwaiter().GetResult(); $stderr = $errors.GetAwaiter().GetResult()
    if ($stderr.Trim()) {
        $bytes = [Text.Encoding]::UTF8.GetBytes($stderr)
        try { Write-CanitoNewFile (Join-Path $directory 'http-validation.stderr.dpapi') ([Convert]::ToBase64String([Security.Cryptography.ProtectedData]::Protect($bytes,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser))) }
        finally { [Array]::Clear($bytes,0,$bytes.Length) }
    }
    if ($process.ExitCode -ne 0 -or $stderr.Trim()) { throw 'Falló la comprobación HTTP; diagnóstico privado conservado.' }
    $report = $stdout | ConvertFrom-Json
    if ($report.status -cne 'PRODUCTION_HTTP_AUTH_AND_MODULES_OK') { throw 'Resultado HTTP no autorizado.' }
    Write-CanitoNewFile (Join-Path $directory 'http-authenticated-validation.json') $stdout
    $report | ConvertTo-Json -Depth 5
    Show-CanitoPhase10Completion -Report $report
} catch {
    if ($opened) {
        if (-not (Test-Path -LiteralPath $gate) -and (Test-Path -LiteralPath $preservedGate)) { Move-Item -LiteralPath $preservedGate -Destination $gate }
        $null = Invoke-CanitoPrivateProcess 'D:\xampp\php\php.exe' @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','log_errors=0','artisan','down','--no-interaction') '' (Join-Path $directory 'artisan-down-recovery.out')
    }
    throw
} finally {
    if ($null -ne $process -and $null -ne $process.StartInfo) { try { $process.StandardInput.Close() } catch {} }
    $payload = $null; $process.Dispose()
}
