# Farmacia Canito: preparación de actualización en producción

Estado: PREPARADO, NO ACTIVADO. No se ha ejecutado respaldo, restauración, DDL, DML, cambio de cuentas ni mantenimiento de producción con estos auxiliares. La siguiente autorización debe aprobar primero la segregación de credenciales y la barrera de escritores. No ejecutar las doce etapas de forma general ni mediante `migrate`.

Revisión operativa actualizada: [canito_production_audit.md](canito_production_audit.md). La observación actual está en [canito_production_access.audit.json](canito_production_access.audit.json), y la línea base de lectura en [canito_production_baseline.audit.json](canito_production_baseline.audit.json). Ninguno es un respaldo ni acredita una ventana sin escritores.

## Destino e inventario

Destino único del ejecutor: TCP `127.0.0.1:3306`, `farmacia`, MariaDB `10.11.16-MariaDB`, `server_id=1`, `D:/xampp/mysql/data`, ejecutable `D:/xampp/mysql/bin/mysqld.exe`. El PID se descubre y contrasta en cada operación; no se fija un PID antiguo. El observador conecta por TCP y comprueba `CURRENT_USER() = root@localhost`, que es la cuenta realmente seleccionada por este servidor. El ejecutor exige `canito_adecuacion@127.0.0.1`.

Punto de partida comprobado: 34 tablas InnoDB, 34 PK, 28 FK, 4 UNIQUE físicos, 0 CHECK y 29 migraciones. El número de registros es dinámico: no reutilizar los 54 registros originales ni los 66 finales del laboratorio. Cache y sesiones deben quedar congeladas junto con los demás escritores durante cada respaldo/comparación. Conservar `remember_token` y su valor, contraseñas y todos los registros existentes.

Las 41 migraciones permanecen intactas. Se invoca directamente `up()` de UN archivo seleccionado y se añade UNA fila a `migrations` después de la verificación física. El adaptador común despacha a producción exclusivamente con modo `PRODUCTION` y contexto privado armado por este ejecutor. Una invocación directa sin ese contexto se rechaza. `CanitoExecutionFence.php` y el circuito `REHEARSAL` no se modifican: producción tiene una política distinta, limitada al esquema, que debe aprobarse operativamente.

## Barrera operativa e impacto sobre las otras tres bases

No activar `read_only` global, bloquear root/pma, revocar PUBLIC/PROXY globalmente, detener XAMPP ni usar `FLUSH TABLES ... WITH READ LOCK`. Estas medidas afectarían a otras bases. Tampoco usar `LOCK TABLES` como garantía para toda la secuencia: empezar una transacción libera esos bloqueos y una sesión con ellos no puede crear las tablas nuevas. Referencias: [LOCK TABLES](https://mariadb.com/docs/server/reference/sql-statements/transactions/lock-tables), [FLUSH](https://mariadb.com/docs/server/reference/sql-statements/administrative-sql-statements/flush-commands/flush).

Se exige, con autorización separada:

1. Crear las cuentas de `canito_production_accounts.json`, con contraseñas independientes y permisos SOLO sobre `farmacia`. El ejecutor necesita SELECT para verificar/exportar metadatos propios, INSERT para historial, UPDATE para los tres estados, CREATE para las tres tablas, ALTER para columnas/índices/restricciones/renombrado y DROP para retirar la columna aprobada/renombrar. Ningún privilegio global, GRANT OPTION, rol o PROXY. No necesita PROCESS, READ_ONLY ADMIN ni lectura de mysql. El observador administrativo ya existente realiza las consultas privilegiadas; devuelve únicamente metadatos, sin verificadores.
2. Activar el perfil de aplicación dedicado mediante el callback de `canito_production_bootstrap_hook.php`, adaptado en `bootstrap/app.php` antes del registro de proveedores. No está instalado ahora. El perfil privado `D:/respaldos_canito/produccion/secretos/aplicacion.json` contiene únicamente `username` y `password`; usar `canito_app_farmacia`. No modificar `.env`. Descartar de forma controlada la caché de configuración si existiera y comprobar cada proceso de Farmacia, no solamente la petición web.
3. Instalar el fragmento `canito_production_http_gate.conf` al principio del `.htaccess` de Farmacia. Revisar módulos y todos los alias/rutas HTTP antes de crear `farmacia.closed`. Debe devolver 503 y `X-Canito-Maintenance: farmacia` ANTES de ejecutar PHP. No basta `artisan down`: Laravel puede escribir sesiones/cache al arrancar. Mantener también el indicador de mantenimiento Laravel. No cerrar Apache globalmente.
4. Detener únicamente colas, programador, tareas Windows, importaciones e integraciones de Farmacia. Hay además un servidor `artisan serve` de Farmacia en **127.0.0.1:8000**, que NO utiliza `.htaccess`: cerrar de forma controlada su supervisor y su hijo PHP, confirmar que no reaparecen y que el puerto queda cerrado. No detener Apache ni mysqld de XAMPP. Inventariar los escritores con PID, servicio/tarea y método de reanudación. Completar `canito_production_writers.example.json`; una lista vacía no prueba que no existan escritores. El generador de evidencia rechaza que sigan abiertos los puertos alternativos inventariados.
5. Con aprobación específica, retirar temporalmente SOLO INSERT/UPDATE/DELETE de `canito_app_farmacia` en `farmacia.*`; conservar SELECT. Registrar sus concesiones previas para restaurarlas después. Las demás cuentas y bases no se cambian. La aplicación no debe seguir usando root por otra ruta.
6. Mantener root habilitado y probar su acceso administrativo sin cambiarlo. Cerrar las demás sesiones administrativas compartidas durante cada etapa. El observador permite sesiones/transacciones de las otras bases SOLO si sus cuentas no pueden acceder a farmacia. Si esas aplicaciones usan root o derechos globales, el ejecutor se detiene: antes habrá que segregar sus credenciales con autorización o acordar una ventana compatible; no las mata ni las bloquea automáticamente.

El observador revisa concesiones globales/de esquema/granulares, roles, PUBLIC, PROXY, límite de conexiones, sesiones, transacciones y dependencias. Un PROXY hacia una cuenta inexistente no añade privilegios efectivos y no se elimina. Una concesión relevante o un objeto externo sin revisión bloquea la ejecución. No se modifica `read_only`; su valor se documenta. El bloqueo local y `GET_LOCK` evitan dos ejecutores cooperantes, pero no sustituyen esta barrera.

Límite explícito: root habilitado puede iniciar una nueva sesión y escribir por decisión administrativa. Una observación periódica no es un bloqueo atómico de ese poder. Se requiere control exclusivo de las credenciales administrativas durante la ventana y compromiso de no intervención. Si eso no puede garantizarse, NO ejecutar; no hay aislamiento absoluto por base equivalente a `read_only` global para un servidor con administradores compartidos. Los archivos JSON son evidencia del operador, no una prueba criptográfica de que todos los procesos externos estén detenidos.

## Comprobación directa de disponibilidad compartida

Durante la ventana, utilizar `Get-CanitoProductionHttpAvailability` del auxiliar de producción. Exige la respuesta PHP 302 y el destino exacto de `http://127.0.0.1/index.php`, además de HTTP 200 y SHA-256 idéntico al archivo local para el icono estático de phpMyAdmin. Las peticiones están limitadas a loopback, sin proxy ni seguimiento de redirecciones. Si `CriticalHttpChecksPassed` es falso, detener el procedimiento y seguir la recuperación prevista.

Mantener además la identidad del proceso/servidor 3306, una lectura `SELECT 1` autenticada y los controles de aislamiento de `CanitoProductionObserver`. La comprobación HTTP no sustituye ninguno de esos requisitos. `-IncludePhpMyAdminPage` añade únicamente un diagnóstico opcional de la interfaz completa: su timeout no acredita una caída de Apache, PHP ni MariaDB y, por sí solo, no ordena revertir el mantenimiento cuando los controles directos obligatorios pasan. No modificar phpMyAdmin ni aumentar sus límites globales para realizar estas comprobaciones.

## Credenciales, evidencias y comandos preparados

Ejecutar en PowerShell 7 como el operador propietario de las evidencias. No poner contraseñas en argumentos, `MYSQL_PWD`, transcripciones o archivos del repositorio. Los archivos privados llevan ACL sin herencia, solo operador, SYSTEM y Administradores. Los archivos temporales `.cnf` se crean sin sobrescribir y se eliminan exclusivamente por su ruta comprobada. Los errores nativos se conservan cifrados con DPAPI CurrentUser; PHP muestra fase y clase, sin SQL, parámetros ni argumentos de excepciones.

Estos comandos SON PARA UNA AUTORIZACIÓN POSTERIOR. Dot-sourcing solo define funciones:

```powershell
Set-Location D:\xampp\htdocs\farmacia
. .\database\canito_production_operations.ps1
Assert-CanitoProductionHost
$admin = Get-Credential -UserName root -Message 'Observador y recuperación de 3306'
$ejecutor = Get-Credential -UserName canito_adecuacion -Message 'Ejecutor limitado a farmacia'
$privado = @{
    observer_user = 'root'; observer_password = $admin.GetNetworkCredential().Password
    executor_user = 'canito_adecuacion'; executor_password = $ejecutor.GetNetworkCredential().Password
}
```

Crear el área de evidencias mediante `Initialize-CanitoProductionEvidenceDirectory 'D:\respaldos_canito\produccion'` SOLO si no existe; preparar de la misma manera `secretos` y los subdirectorios necesarios. Si ya existen, comprobar ACL y no reconstruir automáticamente. No copiar archivos de credenciales del laboratorio.

Guardar primero una inspección y un `--check --stage=1` en archivos NUEVOS de un directorio privado. `--check` solo lee; todavía no prueba el cierre HTTP ni acredita el respaldo, que son obligatorios en ejecución. El PHP se inicia con cinco ajustes de seguridad por proceso y conexión única, sin modificar php.ini/.env.

```powershell
Invoke-CanitoProductionPhp @('--inspect') $privado 'D:\respaldos_canito\produccion\REVISION_NUEVA\inspeccion.json'
Invoke-CanitoProductionPhp @('--check','--stage=1') $privado 'D:\respaldos_canito\produccion\REVISION_NUEVA\preflight.json'
$respaldo = New-CanitoProductionBackup -Stage 1 -Administrator $admin
```

El exportador se llama exactamente con el perfil privado `[client]` TCP/127.0.0.1/3306/root y:

```text
D:\xampp\mysql\bin\mariadb-dump.exe
  --defaults-file=ARCHIVO_PRIVADO_NUEVO.cnf
  --single-transaction --skip-lock-tables --routines --triggers --events
  --hex-blob --complete-insert --skip-extended-insert
  --default-character-set=utf8mb4 farmacia
```

`--defaults-file` debe ser el primer argumento. No incluir `local-infile` ni `connect-timeout` en el perfil del exportador. No usar `--databases`: evita fijar el destino de restauración. El auxiliar conserva salida binaria exacta, verifica salida 0, tamaño, marcador final, SHA-256 y que las instantáneas antes/después coincidan. Cualquier diferencia, incluso cache/sesiones, detiene el procedimiento. Esto NO acredita por sí solo que el SQL sea restaurable.

Preparar, con otra autorización, una instancia de verificación en **127.0.0.1:3317**, server_id 3317, datadir `D:/canito_mariadb_recuperacion/data`, MariaDB 10.11.16; no alterar el laboratorio 3316 ya validado. No está inicializada por estos archivos. Restaurar cada respaldo en una base NUEVA `farmacia_recuperacion_YYYYMMDD_HHMMSS`; si existe, detenerse. El auxiliar comprueba identidad/hash, crea solo esa base en 3317, importa sin `--force`, compara las 34..37 tablas, PK/índices/FK/CHECK/columnas y todas las filas mediante hashes binarios ordenados por PK, estados e historial, y ejecuta CHECK TABLE en la copia:

La plantilla completa es `canito-recovery.ini`; `canito_recovery_preparation.ps1` solo define validaciones y devuelve comandos como TEXTO. No crea directorios, no inicializa datos y no lanza procesos. La inicialización nativa crearía las bases/cuentas del sistema y requiere otra autorización. El runtime de 134 archivos se copia únicamente tras verificar cada SHA-256, sin archivos .ini/.cnf originales. Separar data, run/PID, logs, temporales y secretos; ACL restringidas a operador/SYSTEM/Administradores, sin enlaces ni servicios Windows. Mantener `read_only=1` solo en 3317; su root independiente necesita READ_ONLY ADMIN para la restauración. No cambiar ese valor ni ningún privilegio en 3306.

Antes del primer arranque será obligatorio preparar y verificar el bootstrap de credenciales con red deshabilitada, entrada privada y contraseña NUEVA para root@127.0.0.1 de 3317. No reutilizar la de producción, pasar `--password`, imprimir verificadores ni arrancar con root predeterminado. Ese bootstrap aún no está ejecutado ni habilitado por este paquete. El `data/my.ini` que genere el instalador debe pasar `Assert-CanitoRecoveryGeneratedIniText`; solo se admiten el grupo de servidor aprobado y datadir/port/plugin-dir propios. No registrar un servicio, utilizar shared-memory ni heredar MYSQL_HOME/grupos adicionales de XAMPP.

```powershell
$recuperacion = Get-Credential -UserName root -Message 'Instancia aislada de recuperación 3317'
Invoke-CanitoIndependentRestore -Backup $respaldo.Backup -ExpectedSHA256 $respaldo.SHA256 `
  -SourceSnapshot (Join-Path $respaldo.Directory 'snapshot.json') `
  -OutputDirectory 'D:\respaldos_canito\produccion\RESTAURACION_NUEVA' -RecoveryAdministrator $recuperacion
```

Completar `canito_production_evidence.example.json` en un archivo privado NUEVO: SHA del SQL, instantánea e informe, base restaurada, fecha ISO 8601 con zona posterior al respaldo, operador y huellas protegidas de empleado/rol/usuario. El resultado `--check` ya incluye estas huellas, obtenidas desde la conexión fijada al ejecutor; no copiar huellas antiguas. `Complete-CanitoProductionBackupEvidence` prepara ese archivo solo después de comprobar SQL, informe y preflight. El verificador exige restauración correcta y respaldo de esa etapa idéntico al estado actual. No marcar `restore_verified=true` manualmente sin el informe generado y comprobado.

```powershell
Complete-CanitoProductionBackupEvidence -Backup $respaldo.Backup -ExpectedSHA256 $respaldo.SHA256 `
  -Snapshot (Join-Path $respaldo.Directory 'snapshot.json') `
  -RestoreReport 'D:\respaldos_canito\produccion\RESTAURACION_NUEVA\restauracion.json' `
  -PreflightReport 'D:\respaldos_canito\produccion\REVISION_NUEVA\preflight.json' `
  -Operator 'OPERADOR_VERIFICADOR' -OutputFile 'D:\respaldos_canito\produccion\ETAPA_NUEVA\evidencia.json'
```

## Una etapa por autorización y por comando

Antes de cada etapa: escritores aislados, respaldo actualizado restaurado y verificado, inventario de escritores vigente, y comprobación física de todas las etapas anteriores. Crear una prueba operativa NUEVA inmediatamente antes de ejecutar (caduca a los 60 segundos; si caduca, detenerse y renovar antes de empezar, nunca reintentar DDL parcial):

```powershell
$etapa = 1 # fijar SOLO la etapa autorizada
$prueba = 'D:\respaldos_canito\produccion\ETAPA_NUEVA\operacion.json'
New-CanitoProductionProof -Stage $etapa -WriterInventory 'D:\respaldos_canito\produccion\escritores.json' `
  -ProtectedManifest 'D:\xampp\htdocs\farmacia\database\canito_production_protected.sha256.json' -OutputFile $prueba
$sha = (Get-FileHash -LiteralPath $prueba -Algorithm SHA256).Hash.ToLowerInvariant()
$argumentos = @('--execute',"--stage=$etapa","--proof=$prueba","--proof-sha256=$sha",
  '--evidence=D:\respaldos_canito\produccion\ETAPA_NUEVA\evidencia.json')
Invoke-CanitoProductionPhp $argumentos $privado `
  'D:\respaldos_canito\produccion\ETAPA_NUEVA\resultado.json'
```

No usar un bucle para ejecutar las doce. Revisar el resultado y autorizar la siguiente. Generar/verificar respaldo posterior; conservar original y SHA. Un resultado de `up()` satisfactorio no equivale al cierre de etapa si falta ese respaldo. Antes de la siguiente etapa debe acreditarse su restauración separada.

| Etapa | Migración (prefijo 2026_11_09_) | Tablas / PK / FK / UNIQUE / CHECK | Historial |
|---|---|---|---|
| 1 | 043420_adecuar_nombres_detalles_venta | 34 / 34 / 28 / 4 / 0 | 30 |
| 2 | 043421_adecuar_nulabilidad_catalogos | 34 / 34 / 28 / 4 / 0 | 31 |
| 3 | 043422_adecuar_nulabilidad_operaciones | 34 / 34 / 28 / 4 / 0 | 32 |
| 4 | 043423_incorporar_columnas_presentaciones_y_lotes | 34 / 34 / 28 / 4 / 0 | 33 |
| 5 | 043424_normalizar_estados_catalogos | 34 / 34 / 28 / 4 / 0 | 34 |
| 6 | 043425_incorporar_indices_unicos_canito | 34 / 34 / 28 / 21 / 0 | 35 |
| 7 | 043426_incorporar_claves_foraneas_canito | 34 / 34 / 32 / 21 / 0 | 36 |
| 8 | 043427_incorporar_checks_canito | 34 / 34 / 32 / 21 / 109 | 37 |
| 9 | 043428_retirar_cod_barra_producto_preservado | 34 / 34 / 32 / 21 / 109 | 38 |
| 10 | 043436_create_26_existencia_presentacion_table | 35 / 35 / 34 / 22 / 110 | 39 |
| 11 | 043439_create_27_movimiento_presentacion_table | 36 / 36 / 39 / 26 / 116 | 40 |
| 12 | 043440_create_28_detalle_movimiento_presentacion_table | 37 / 37 / 42 / 27 / 118 | 41 |

Los 27 UNIQUE físicos incluyen los 25 del negocio y los dos originales de Laravel. La verificación compartida contrasta columnas, tipos, NULL/DEFAULT/collation, columna generada STORED, PK por columnas/orden, UNIQUE/FK por columnas/orden/RESTRICT y CHECK canónicos; no solamente cantidades o nombres. Se conserva el prefijo exacto del historial y cada fila previa; solo etapa 5 cambia `Activo` a `ACTIVO` en empleado, rol y usuario. Las tablas nuevas deben quedar vacías. La cuenta nueva no tiene DELETE y el filtro SQL rechaza escrituras administrativas, tablas auxiliares y referencias a otras bases.

Después de cada etapa autorizada, realizar la comprobación física de lectura y el respaldo POSTERIOR en un directorio nuevo:

```powershell
Invoke-CanitoProductionPhp @('--check',"--stage=$etapa",'--after') $privado `
  'D:\respaldos_canito\produccion\ETAPA_NUEVA\postflight.json'
$posterior = New-CanitoProductionBackup -Stage $etapa -Position After -Administrator $admin
```

El respaldo incluye un manifiesto provisional con etapa/posición, fecha ISO, tamaño, SHA-256, instantánea, tablas, registros reales e historial. `restore_verified` sigue falso hasta comprobar la copia en 3317. No reutilizar una línea base observada con la aplicación abierta. La instantánea conserva nombres físicos y DDL exactos, incluyendo el destino real de las FK; la normalización de nombres solo se usa para seguir el renombrado de etapa 1. No se acepta una restauración con nombres distintos aunque parezcan equivalentes conceptualmente. Los contadores AUTO_INCREMENT también se contrastan.

## Recuperación y acceso del administrador

Ante fallo: DETENER, mantener cerrada solo Farmacia, conservar SQL/errores DPAPI/pruebas/snapshots/historial y obtener lectura física del estado parcial con root. No reintentar, no editar una migración aplicada, no eliminar filas de historial y no ejecutar rollback automático. El DDL puede haber quedado confirmado aunque una excepción aparezca después: [DDL con commit implícito](https://mariadb.com/docs/server/reference/sql-statements/transactions/sql-statements-that-cause-an-implicit-commit).

Root sigue habilitado, con la contraseña y privilegios anteriores; no hace falta desbloquearlo, reiniciar XAMPP ni usar skip-grant-tables. Verificar SHA del respaldo elegido y su informe de restauración. Con NUEVA autorización, decidir entre corrección explícita del defecto o restauración completa de **farmacia únicamente** desde el último punto coherente. No importar encima del esquema parcial: tablas renombradas/nuevas podrían sobrevivir. Una reconstrucción limpia de farmacia sería destructiva y requiere aprobación específica y un script revisado con nombre exacto; por eso NO se incluye una función que la ejecute automáticamente. No tocar otras bases ni sus concesiones.

Después de una recuperación autorizada: verificar todas las tablas/datos/historial/restricciones y comprobar acceso antes de abrir HTTP o reanudar tareas. Si se vuelve al respaldo anterior a la etapa 5, los estados volverán a `Activo`: la aplicación actual exige `ACTIVO`, por lo que hará falta autorizar la normalización controlada o la vuelta compatible de la aplicación; no resetear contraseñas para resolver ese problema. Al finalizar correctamente las doce, los estados ACTIVO permiten recuperar el acceso del administrador sin cambiar su hash. Probar autenticación después de aprobar la reapertura; una prueba real de login escribe cache/sesión y no corresponde a esta preparación de solo lectura.

Restituir únicamente los permisos DML documentados de la cuenta de Farmacia, retirar su indicador HTTP/mantenimiento y reanudar solo sus escritores tras las verificaciones y autorización. Conservar cuenta administrativa de recuperación y todos los respaldos/evidencias; revisar la retirada posterior del ejecutor con aprobación separada.

## Condiciones pendientes, no simuladas como resueltas

No están creadas las cuentas dedicadas, no está instalado el perfil ni la barrera Apache, no se ha pausado ningún escritor ni modificado ningún GRANT. No existe aún el nuevo respaldo/restauración de producción ni la instancia 3317. No se ha realizado una prueba real de DDL del adaptador de producción. Las pruebas offline cubren políticas/compilación/rechazos y regresión del adaptador común, pero no demuestran el cierre de escritores externos, los permisos efectivos de cuentas futuras ni recuperación real. Todo eso debe acreditarse antes de habilitar la primera escritura.

La lectura CIM del proceso requiere permisos de Windows suficientes (comprobada con elevación de solo lectura). Además, compartir servidor implica compartir CPU/disco: no se bloquean las otras bases, pero hay que observar su latencia durante respaldo y DDL. No se promete impacto de recursos nulo.

## Archivos para revisión

| Archivo | Preparación |
|---|---|
| app/Support/CanitoProduction.php | Identidad, exclusión, filtro SQL, evidencia, una etapa, conservación e integridad |
| app/Support/CanitoProductionObserver.php | Metadatos administrativos proyectados y aislamiento limitado al esquema |
| app/Support/CanitoProductionApplicationProfile.php | Perfil opcional de credenciales de aplicación; no activado |
| app/Support/CanitoSchemaAdequacy.php | Único auxiliar existente modificado: despacho explícito y verificación física compartida |
| database/canito_production.php | CLI separada para inspección, instantánea, check, etapa individual y comprobación de restauración |
| database/canito_production_operations.ps1 | Comandos privados, ACL, opciones del exportador, SHA-256, restauración aislada y evidencia |
| database/canito_production_bootstrap_hook.php | Callback de integración pendiente de autorización |
| database/canito_production_http_gate.conf | Fragmento Apache pendiente de instalación |
| database/canito_production_accounts.json | Definición de cuentas/permisos, sin SQL ejecutado ni contraseñas |
| database/canito_production_evidence.example.json | Plantilla de respaldo/restauración; indicadores inicialmente falsos |
| database/canito_production_writers.example.json | Inventario operativo pendiente de completar |
| database/canito_production_protected.sha256.json | Copia del manifiesto de los 45 archivos protegidos |
| database/canito_production_preparation.json | Resultados de esta preparación y requisitos pendientes |
| database/canito_production_bundle.sha256.json | SHA-256 del paquete preparado; se comprueba antes de utilizar los auxiliares |
| tests/Unit/CanitoProductionPolicyTest.php | Políticas de conexión/alcance/credenciales/evidencias |
| tests/Feature/CanitoProductionTest.php | Rechazos, compilación offline, aislamiento, conservación y PowerShell sin clientes reales |
| database/canito_production_runbook.md | Este procedimiento; no ejecuta operaciones |
| database/canito-recovery.ini | Configuración completa para 127.0.0.1:3317, sin activar |
| database/canito_recovery_preparation.ps1 | Validadores de configuración/runtime/identidad y comandos futuros como texto |
| database/canito-rehearsal-runtime.sha256.json | Manifiesto existente de 134 archivos, reutilizado sin modificarlo |
| database/canito_production_audit.md | Hallazgos y revisión individual de las doce etapas |
| database/canito_production_access.audit.json | Metadatos actuales de accesos, sin credenciales ni verificadores |
| database/canito_production_baseline.audit.json | Observación de estructura/datos; NO es respaldo ni autorización |
