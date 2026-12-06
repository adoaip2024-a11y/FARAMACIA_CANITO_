# Versionado, publicación y recuperación

Revisión al 2026-12-06. Cada publicación, cambio de instalación o recuperación sobre una base requiere autorización para ese alcance.

## Estado del repositorio

El destino oficial es [adoaip2024-a11y/FARAMACIA_CANITO_](https://github.com/adoaip2024-a11y/FARAMACIA_CANITO_).

- El directorio de XAMPP es `D:\xampp\htdocs\farmacia`. `main` y `v0.1.0-base` identifican la base `d263c0f`.
- `feature/catalogos-clientes` conserva la etapa A en `78b8bcc`. `feature/catalogos-farmaceuticos` contiene las etapas B y C con `b1ec23a` como último commit funcional. `v0.2.0-catalogos` identifica ese avance y su documentación.
- Autenticar con Git Credential Manager. Comprobar en GitHub la visibilidad y las referencias en el momento de cada publicación. El alcance del proyecto requiere un repositorio privado.

## Verificar y publicar un avance autorizado

1. Verificar `git status --short --branch` y las URLs de lectura y escritura de `origin`. Comprobar que GitHub reporte visibilidad privada y que las referencias remotas correspondan al historial autorizado. Ante una discrepancia, detener la publicación y conservar los commits locales.
2. Revisar los archivos que se van a versionar y los objetos salientes. Añadir rutas explícitas. Conservar los bytes y las huellas de las 41 migraciones.
3. Crear commits identificables y una etiqueta anotada sobre la revisión verificada. Conservar los avances locales y los commits ya publicados.
4. Publicar únicamente las referencias autorizadas con un push normal. Para estas etapas, las referencias son `feature/catalogos-clientes`, `feature/catalogos-farmaceuticos` y `v0.2.0-catalogos`. `main` se integra mediante un PR revisado y autorizado.

Usar esta consulta para comparar las referencias en GitHub con las locales:

```powershell
git remote get-url origin
git remote get-url --push origin
git ls-remote --symref origin HEAD refs/heads/main refs/heads/feature/catalogos-clientes refs/heads/feature/catalogos-farmaceuticos "refs/tags/v0.2.0-catalogos*"
git rev-parse "v0.2.0-catalogos^{commit}"
```

La referencia `^{}` de una etiqueta anotada identifica su commit. Inspeccionar los resultados y validar la ascendencia antes de avanzar una rama existente. La publicación conserva el historial remoto y las referencias ajenas.

## Estrategia de ramas y versiones

- `main`: código estable y revisado; integración mediante PR.
- `feature/<funcionalidad>`: tareas acotadas; por ejemplo `feature/clientes-crud` o `feature/catalogos-auxiliares`.
- `fix/<problema>`: correcciones verificadas.
- Commits descriptivos: `docs: documentar estado real del catálogo`, `feat(clientes): registrar y editar clientes` o `fix(catalogo): ...`, únicamente si ese cambio existe.
- `v0.1.0-base` identifica el código estable. `v0.2.0-catalogos` identifica el avance de catálogos y su documentación. El alcance de la configuración y de las pruebas está registrado en [Estado del proyecto](ESTADO_PROYECTO.md).
- Registrar en cada PR problema, comportamiento resultante, pruebas ejecutadas, límites y cambios de configuración/activación pendientes.

## Archivos y publicación

El inventario local de revisión está en `output/` y **no debe publicarse automáticamente**. Excluye `vendor` y `node_modules` de sus recuentos. La clasificación automática no equivale a una aprobación para hacer commit.

Publicables tras revisión: código `app/`, rutas, vistas/JS/CSS fuente, modelos, validaciones, pruebas, factories sintéticas, migraciones originales intactas, definición de esquema, documentación, archivos lock y configuración sin valores privados. `.env.example` tiene campos de clave y contraseña vacíos o NULL y un correo de ejemplo. El seeder inicial y su prueba usan datos ficticios; no contienen los datos personales del administrador local. No se ejecutó el seeder.

Excluir o revisar expresamente:

- `.env` y sus variantes reales; permitir solo una plantilla saneada.
- Credenciales, PAT, claves privadas, archivos DPAPI, perfiles locales privados y archivos de opciones de cliente.
- Respaldos SQL, SQLite, directorios de datos, logs, sesiones, cachés, archivos temporales y evidencias con datos o tokens.
- Todo `output/` por defecto. Hay HTML, imágenes, informes operativos y referencias a datos; compartir solo evidencias redactadas y aprobadas de forma individual.
- `public/build`, `public/hot`, `public/storage`, `vendor` y `node_modules` son generados o dependencias.
- Los auxiliares y manifiestos `database/canito_*` necesitan revisión de portabilidad y seguridad; no son simples archivos de aplicación genéricos.
- Los dos SQL de infraestructura en `database/` son plantillas de código, no respaldos reales identificados. No excluirlos o incluirlos sin revisar sus usos y contenidos. No contienen por sí solos autorización para ejecutar GRANT.

### Exclusiones aplicadas a la base local

El `.gitignore` revisado excluye `.env` y variantes salvo `.env.example`, credenciales, DPAPI, claves, opciones privadas de clientes, respaldos SQL, SQLite, archivos físicos de MariaDB, `output/`, informes operativos privados, dependencias, cachés, sesiones, logs y temporales. Conserva los marcadores `.gitignore` de los directorios de Laravel.

Las únicas excepciones SQL son `database/canito-rehearsal-grants.sql` y `database/canito-rehearsal-metadata.sql`: plantillas de infraestructura revisadas, sin datos ni credenciales reales. No constituyen autorización para ejecutarlas.

Los informes `database/*.audit.json`, el informe operativo de producción, su preparación y `canito_production_protected.sha256.json` se conservan localmente y quedan fuera de Git. Los auxiliares que dependen de esas entradas no están listos para ejecutarse desde un clon: necesitan metadatos locales verificados y autorización. No sustituirlos por archivos vacíos ni desactivar sus controles. Los manifiestos de código y runtime sin datos privados sí se conservan.

Comprobar con `git check-ignore` y revisar los blobs seleccionados antes de cada commit. `.gitignore` no elimina secretos de un historial anterior. Los archivos excluidos no se borran del equipo.

## Recuperación de código con historia conservada

Preferir una rama de corrección y un PR con revert:

```text
git log --oneline --decorate
git switch -c fix/revertir-cambio main
git revert <commit-revisado>
```

Son ejemplos para un repositorio ya inicializado y autenticado. No ejecutar con cambios locales sin revisar. Un merge commit requiere evaluar el parent apropiado; no añadir `-m` mecánicamente. No usar reset destructivo o force push para simular recuperación. Probar el revert, revisar el diff y solicitar aprobación para publicar e integrar.

Si se necesita inspeccionar un tag anterior, hacerlo en un checkout/worktree independiente autorizado. No sobrescribir la instalación activa ni copiar credenciales al checkout.

## Recuperación de base de datos

Git contiene estructura y código, no los datos reales ni las credenciales. Mantener respaldos fuera del directorio web y del repositorio, con ACL privadas, SHA-256 y evidencia de restauración independiente.

Antes de cualquier adecuación futura: identificar servidor/proceso/base, evaluar escritores de la farmacia sin afectar otras aplicaciones, disponer de respaldo consistente y verificar su restauración en un destino nuevo. No inferir consistencia de sesiones volátiles comparándolas contra producción después de exportar: comparar contra el respaldo y su instantánea aprobada.

La instancia 3317 y sus copias ya existen. No inicializar, reinstalar, restaurar encima ni iniciar otro proceso. Las acciones Resume/Verify usan el procedimiento aprobado y solo se ejecutan con autorización y previa comprobación de estado. No cambiar `read_only=1` ni conceder permisos para evitar un error.

Ante un fallo parcial de DDL: detener el ejecutor, conservar evidencias y controles de disponibilidad, identificar la última etapa físicamente verificada y decidir una recuperación explícita. No repetir una migración registrada ni intentar rollback automático. Una restauración sobre producción requiere aprobación específica y un plan que conserve datos posteriores; no confundirla con revert de Git.

## Reversión de activación de rutas

La activación de catálogos pasó de 58 a 63 rutas en XAMPP. Para una activación futura, respaldar privadamente la caché vigente con SHA-256 y su ACL, identificar el commit y generar una candidata desde el directorio principal. Comparar el inventario de rutas y middleware. Durante el reemplazo, usar la barrera temporal exclusiva de Farmacia y verificar las huellas antes de retirarla.

Ante un fallo de activación, recuperar el commit operativo anterior y la caché respaldada como una pareja. Confirmar la huella, la ACL, la identidad de los procesos y el acceso local. En el inventario de integridad se debe resolver cada ruta contra el directorio del proyecto y comparar sus rutas canónicas de Windows. La huella de la caché anterior se verifica en el respaldo, y la huella esperada de la candidata se verifica en el archivo activo.

Las sesiones de producción están en MariaDB; un GET puede escribirlas o limpiarlas. La verificación HTTP necesita autorización compatible con ese comportamiento. No cambiar `.env` o el driver para eludir la restricción.
