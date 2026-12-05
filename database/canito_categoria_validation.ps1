#requires -Version 7.4
$ErrorActionPreference='Stop'
Set-StrictMode -Version Latest
$project='D:\xampp\htdocs\farmacia'
. (Join-Path $project 'database/canito_recovery_operations.ps1') -LibraryOnly
. (Join-Path $project 'database/canito_production_operations.ps1')
$module=Get-Module CanitoRecoveryOperations
$server=& $module {Assert-CanitoRecoveryHost}
$before=& $module {Read-RecoveryIdentity}
$backup='D:\respaldos_canito\produccion\despues_etapa12_20261204_091644_4d8699daf44946788c3a542ac9204faa\farmacia.sql'
$expected='ea3f535f0d35d6de69d26eb7f632ad1caf710cd5859eb381c28499ecd8e6f928'
$source=Join-Path ([IO.Path]::GetDirectoryName($backup)) 'snapshot.json'
$sourceHash='2e49a54ff659a6b944fd93baa2f7a1139bc4f860fd5555833ba141f836b6746f'
if((Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash.ToLowerInvariant() -cne $expected -or
 (Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash.ToLowerInvariant() -cne $sourceHash){throw 'Respaldo o instantánea distintos de los aprobados.'}
if(Select-String -LiteralPath $backup -Pattern '^\s*(USE\s|CREATE\s+DATABASE|DROP\s+DATABASE|SET\s+GLOBAL)' -Quiet){throw 'El respaldo fija un destino o modifica controles globales.'}
$protected=@(Get-Content -LiteralPath (Join-Path $project 'output/categorias_protegidos_antes_20261204.json') -Raw|ConvertFrom-Json)
foreach($file in $protected){if((Get-FileHash -LiteralPath $file.Path -Algorithm SHA256).Hash -cne $file.SHA256){throw 'Cambió un archivo protegido.'}}
$stamp=[DateTimeOffset]::Now.ToOffset([TimeSpan]::FromHours(-4)).ToString('yyyyMMdd_HHmmss')
$nonce=[guid]::NewGuid().ToString('N')
$database='farmacia_recuperacion_'+$stamp
if(@($before.schemas) -ccontains $database){throw 'La base nueva ya existe. No se reutiliza.'}
$directory=Join-Path $script:CanitoProductionRoot ('categorias_validacion_'+$stamp+'_'+$nonce.Substring(0,8))
Initialize-CanitoProductionEvidenceDirectory $directory
Initialize-CanitoProductionEvidenceDirectory (Join-Path $directory 'views')
$credential=& $module {Read-RecoveryCredential}
if($credential.host -cne '127.0.0.1' -or [int]$credential.port -ne 3317 -or $credential.username -cne 'root'){throw 'Credencial ajena a recuperación 3317.'}
$secure=ConvertTo-SecureString $credential.password -AsPlainText -Force
$admin=[pscredential]::new('root',$secure)
$options=Join-Path $directory 'client-private.cnf'
Write-CanitoNewFile $options (New-CanitoDumpOptions $admin 3317)
$client=@(Get-CanitoProductionRecoveryClientArguments $options)
$privilegeQuery=@'
SELECT JSON_OBJECT('privileges',GROUP_CONCAT(PRIVILEGE_TYPE ORDER BY PRIVILEGE_TYPE), 'read_only_admin',SUM(PRIVILEGE_TYPE='READ_ONLY ADMIN')) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=CONCAT(CHAR(39),'root',CHAR(39),'@',CHAR(39),'127.0.0.1',CHAR(39));
'@
try{
 $identityFile=Join-Path $directory 'identity-before.json'
 Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' $client (Get-CanitoProductionRecoveryIdentityQuery $database) $identityFile
 $identity=Get-Content -LiteralPath $identityFile -Raw|ConvertFrom-Json
 Assert-CanitoProductionRecoveryFlags $identity
 if($identity.exists -ne 0 -or $identity.version -cne '10.11.16-MariaDB' -or $identity.port -ne 3317 -or $identity.server_id -ne 3317 -or
  $identity.account -cne 'root@127.0.0.1' -or $identity.bind_address -cne '127.0.0.1' -or
  $identity.datadir.Replace('\','/').TrimEnd('/') -ine 'D:/canito_mariadb_recuperacion/data' -or
  $identity.basedir.Replace('\','/').TrimEnd('/') -ine 'D:/canito_mariadb_recuperacion/runtime' -or
  $identity.plugin_dir.Replace('\','/').TrimEnd('/') -ine 'D:/canito_mariadb_recuperacion/runtime/lib/plugin' -or
  $identity.pid_file.Replace('\','/') -ine 'D:/canito_mariadb_recuperacion/run/canito-recuperacion.pid' -or
  [int](Get-Content -LiteralPath $identity.pid_file -Raw) -ne $server.PID){throw 'Identidad de destino rechazada.'}
 $privilegeFile=Join-Path $directory 'privileges-before.json'
 Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' $client $privilegeQuery $privilegeFile
 $privileges=Get-Content -LiteralPath $privilegeFile -Raw|ConvertFrom-Json
 if($privileges.read_only_admin -ne 1){throw 'La credencial no permite escribir manteniendo read_only=1. Se requiere autorización; no se cambia ninguna protección.'}
 foreach($required in @('CREATE','SELECT','INSERT','UPDATE','DELETE')){if($privileges.privileges.Split(',') -cnotcontains $required){throw ('Falta un permiso existente: '+$required)}}
 $sourceSnapshot=Get-Content -LiteralPath $source -Raw|ConvertFrom-Json
 $charset=$sourceSnapshot.database_defaults.charset;$collation=$sourceSnapshot.database_defaults.collation
 if($charset -cnotmatch '^[a-z0-9_]+$' -or $collation -cnotmatch '^[a-z0-9_]+$'){throw 'Valores de la base no válidos.'}
 Write-CanitoNewFile (Join-Path $directory 'operation.json') (@{database=$database;port=3317;pid=$server.PID;backup=$backup;backup_sha256=$expected;read_only=1;created_at=(Get-CanitoProductionTimestamp)}|ConvertTo-Json)
 Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' $client ('CREATE DATABASE `'+$database+'` CHARACTER SET '+$charset+' COLLATE '+$collation+';') (Join-Path $directory 'create.out')
 Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' ($client+@('--database='+$database)) '' (Join-Path $directory 'import.out') $backup
 $private=@{restore_port=3317;restore_user='root';restore_password=$credential.password}|ConvertTo-Json -Compress
 $arguments=@('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0','-d','log_errors=0','database/canito_production.php')+@(Get-CanitoProductionRestoreCheckArguments $database $expected $source $sourceHash)
 Invoke-CanitoPrivateProcess 'D:\xampp\php\php.exe' $arguments $private (Join-Path $directory 'restore-verification.json')
 $restored=Get-Content -LiteralPath (Join-Path $directory 'restore-verification.json') -Raw|ConvertFrom-Json
 if($restored.status -cne 'OK' -or $restored.tables -ne 37 -or -not $restored.all_columns_equal -or -not $restored.all_structure_equal -or -not $restored.check_table_ok){throw 'La restauración no coincide. No se ejecutan pruebas.'}
 $job=@{host='127.0.0.1';port=3317;database=$database;username='root';password=$credential.password;nonce=$nonce;expected_pid=[int]$server.PID;private_directory=$directory}
 Invoke-CanitoPrivateProcess 'D:\xampp\php\php.exe' @('-d','zend.exception_ignore_args=1','-d','display_errors=0','-d','display_startup_errors=0','-d','log_errors=0','database/canito_categoria_validation.php') ($job|ConvertTo-Json -Compress) (Join-Path $directory 'test-result.json')
 $result=Get-Content -LiteralPath (Join-Path $directory 'test-result.json') -Raw|ConvertFrom-Json
 if($result.status -cne 'PASSED' -or (Get-FileHash -LiteralPath $result.report -Algorithm SHA256).Hash.ToLowerInvariant() -cne $result.sha256){throw 'Las pruebas no terminaron correctamente.'}
 $after=& $module {Read-RecoveryIdentity}
 $expectedSchemas=@($before.schemas)+@($database)
 if(@(Compare-Object -ReferenceObject @($expectedSchemas|Sort-Object -CaseSensitive) -DifferenceObject @($after.schemas|Sort-Object -CaseSensitive) -CaseSensitive).Count -ne 0){throw 'Cambió el conjunto de bases de datos.'}
 $serverAfter=& $module {Assert-CanitoRecoveryHost}
 if($serverAfter.PID -ne $server.PID){throw 'Cambió el proceso de 3317.'}
 Invoke-CanitoPrivateProcess 'D:\xampp\mysql\bin\mariadb.exe' $client $privilegeQuery (Join-Path $directory 'privileges-after.json')
 if([IO.File]::ReadAllText($privilegeFile) -cne [IO.File]::ReadAllText((Join-Path $directory 'privileges-after.json'))){throw 'Cambiaron los privilegios.'}
 foreach($file in $protected){if((Get-FileHash -LiteralPath $file.Path -Algorithm SHA256).Hash -cne $file.SHA256){throw 'Cambió un archivo protegido.'}}
 $final=@{status='PASSED';database=$database;private_directory=$directory;report=$result.report;sha256=$result.sha256;read_only_before=1;read_only_after=$after.read_only;pid=$server.PID;previous_databases_preserved=$true;privileges_unchanged=$true;protected_files_unchanged=$true;SQL3306=$false}
 Write-CanitoNewFile (Join-Path $directory 'closure.json') ($final|ConvertTo-Json)
 $final|ConvertTo-Json -Compress
}finally{
 if(Test-Path -LiteralPath $options){Remove-Item -LiteralPath $options -ErrorAction Stop}
 $credential=$null;$admin=$null;$secure=$null;$private=$null;$job=$null
}
