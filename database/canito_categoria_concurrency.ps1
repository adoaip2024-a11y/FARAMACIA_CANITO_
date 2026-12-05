#requires -Version 7.4
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$job=[Console]::In.ReadToEnd() | ConvertFrom-Json
if($job.profile.host -cne '127.0.0.1' -or [int]$job.profile.port -ne 3317 -or $job.mode -cne 'create' -or @($job.payloads).Count -ne 2 -or
 $job.profile.database -cnotmatch '^farmacia_recuperacion_[0-9]{8}_[0-9]{6}$' -or [int]$job.profile.expected_pid -le 0){throw 'Trabajo fuera de categorías/3317.'}
$workers=@()
try{
 foreach($data in $job.payloads){
  $info=[Diagnostics.ProcessStartInfo]::new()
  $info.FileName='D:\xampp\php\php.exe';$info.UseShellExecute=$false;$info.CreateNoWindow=$true
  $info.WorkingDirectory='D:\xampp\htdocs\farmacia'
  $info.RedirectStandardInput=$true;$info.RedirectStandardOutput=$true;$info.RedirectStandardError=$true
  $info.StandardInputEncoding=[Text.UTF8Encoding]::new($false)
  foreach($arg in @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','log_errors=0','database/canito_categoria_validation.php','--worker')){$info.ArgumentList.Add($arg)}
  foreach($key in @('MYSQL_PWD','MYSQL_HOME','MYSQL_GROUP_SUFFIX','MARIADB_GROUP_SUFFIX','MYSQL_TEST_LOGIN_FILE','PHPRC','PHP_INI_SCAN_DIR')){$null=$info.Environment.Remove($key)}
  $process=[Diagnostics.Process]::new();$process.StartInfo=$info;$null=$process.Start()
  $payload=@{profile=$job.profile;data=$data}|ConvertTo-Json -Depth 12 -Compress
  $process.StandardInput.WriteLine($payload)
  $workers+=@{Process=$process;Ready=$process.StandardOutput.ReadLineAsync();ErrorTask=$process.StandardError.ReadToEndAsync()}
 }
 foreach($worker in $workers){if(-not $worker.Ready.Wait(15000) -or $worker.Ready.GetAwaiter().GetResult() -cne 'READY'){throw 'Un ejecutor no llegó a la barrera.'}}
 foreach($worker in $workers){$worker.Process.StandardInput.WriteLine('GO');$worker.Process.StandardInput.Close();$worker.Output=$worker.Process.StandardOutput.ReadToEndAsync()}
 $results=@()
 foreach($worker in $workers){
  if(-not $worker.Process.WaitForExit(20000)){throw 'Tiempo agotado, sin reintentos.'}
  $output=$worker.Output.GetAwaiter().GetResult();$diagnostic=$worker.ErrorTask.GetAwaiter().GetResult()
  if($diagnostic.Trim() -or $worker.Process.ExitCode -ne 0){throw 'Falló un ejecutor concurrente; se conserva la base.'}
  $results+=@($output|ConvertFrom-Json)
 }
 $results|ConvertTo-Json -Depth 12 -Compress
}finally{
 foreach($worker in $workers){if(-not $worker.Process.HasExited){$worker.Process.Kill()};$worker.Process.Dispose()}
 $job=$null;$payload=$null
}
