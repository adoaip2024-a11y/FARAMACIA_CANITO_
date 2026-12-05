#requires -Version 7.4
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$raw=[Console]::In.ReadToEnd()
$job=$raw | ConvertFrom-Json
if($job.profile.host -cne '127.0.0.1' -or [string]$job.profile.port -cne '3317' -or
 $job.profile.database -cin @('farmacia_recuperacion_20261127_003811','farmacia_recuperacion_20261127_223635','farmacia_recuperacion_20261128_002650','farmacia_recuperacion_20261128_012252','farmacia_recuperacion_20261128_104904','farmacia_recuperacion_20261128_114507') -or
 $job.profile.database -cnotmatch '^farmacia_recuperacion_[0-9]{8}_[0-9]{6}$' -or
 (-not ($job.profile.expected_pid -is [long] -or $job.profile.expected_pid -is [int])) -or [long]$job.profile.expected_pid -le 0 -or
 $job.mode -cne 'update' -or @($job.payloads).Count -ne 2){throw 'Trabajo concurrente fuera del ámbito autorizado.'}
$workers=@()
try{
 foreach($data in $job.payloads){
  $info=[Diagnostics.ProcessStartInfo]::new()
  $info.FileName='D:\xampp\php\php.exe'
  $info.UseShellExecute=$false
  $info.CreateNoWindow=$true
  $info.WorkingDirectory='D:\xampp\htdocs\farmacia'
  $info.RedirectStandardInput=$true;$info.RedirectStandardOutput=$true;$info.RedirectStandardError=$true
  $info.StandardInputEncoding=[Text.UTF8Encoding]::new($false)
  foreach($arg in @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','log_errors=0','D:\xampp\htdocs\farmacia\database\canito_fase9_persistence.php','--worker')){$info.ArgumentList.Add($arg)}
  foreach($key in @('MYSQL_PWD','MYSQL_HOME','MYSQL_GROUP_SUFFIX','MARIADB_GROUP_SUFFIX','MYSQL_TEST_LOGIN_FILE','PHPRC','PHP_INI_SCAN_DIR')){$null=$info.Environment.Remove($key)}
  $process=[Diagnostics.Process]::new();$process.StartInfo=$info;$null=$process.Start()
  $workerPayload=[ordered]@{profile=$job.profile;mode=$job.mode;data=$data} | ConvertTo-Json -Depth 12 -Compress
  $process.StandardInput.WriteLine($workerPayload)
  $ready=$process.StandardOutput.ReadLineAsync()
  $errorTask=$process.StandardError.ReadToEndAsync()
  $workers+=@{Process=$process;Ready=$ready;ErrorTask=$errorTask}
 }
 foreach($worker in $workers){
  if(-not $worker.Ready.Wait(15000) -or $worker.Ready.GetAwaiter().GetResult() -cne 'READY'){throw 'Un ejecutor no llegó a la barrera previa a la transacción.'}
 }
 foreach($worker in $workers){
  $worker.Process.StandardInput.WriteLine('GO');$worker.Process.StandardInput.Close()
  $worker.Output=$worker.Process.StandardOutput.ReadToEndAsync()
 }
 $results=@()
 foreach($worker in $workers){
  if(-not $worker.Process.WaitForExit(20000)){throw 'Tiempo agotado; no se reintentará la operación.'}
  $output=$worker.Output.GetAwaiter().GetResult()
  $diagnostic=$worker.ErrorTask.GetAwaiter().GetResult()
  if($diagnostic.Trim()) {[Console]::Error.Write($diagnostic);throw 'Diagnóstico inesperado del ejecutor concurrente.'}
  if($worker.Process.ExitCode -ne 0){[Console]::Error.Write($output);throw 'Un ejecutor concurrente terminó con error.'}
  $results+=@($output | ConvertFrom-Json)
 }
 $results | ConvertTo-Json -Depth 12 -Compress
}finally{
 foreach($worker in $workers){
  if(-not $worker.Process.HasExited){$worker.Process.Kill()}
  $worker.Process.Dispose()
 }
 $raw=$null;$job=$null;$workerPayload=$null
}
