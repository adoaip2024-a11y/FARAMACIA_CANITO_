# Versionado, publicación y recuperación

Revisión: 2026-12-05. Este documento prepara procedimientos; no autoriza ejecutarlos.

## Estado del repositorio

URL indicada: `https://github.com/adoaip2024-a11y/FARAMACIA_CANITO_.git`.

- `D:\xampp\htdocs\farmacia` tiene un repositorio local con rama `main` y base identificada por la etiqueta anotada `v0.1.0-base`.
- La consulta de referencias remotas llegó al paso de autenticación y no pudo completarse sin interacción. No se verificaron visibilidad, rama predeterminada, commits, tags o protecciones remotas.
- Se preparó la base local autorizada y `origin` apunta a la URL indicada. La identidad se configura solo en este repositorio: `Farmacia Canito`, con correo noreply del proyecto. No se hizo push ni se alteró el historial remoto.
- Autenticar localmente mediante el mecanismo GitHub aprobado; no escribir contraseñas o tokens en chats, URLs, archivos versionados o documentación.

## Importación propuesta sin perder historial

1. Autenticar y leer referencias, rama predeterminada e historial del repositorio exacto.
2. Revisar el inventario local y reforzar exclusiones con autorización. Confirmar visibilidad y permisos del remoto sin asumir que sea privado.
3. Si el remoto ya tiene historia, preparar un clon de integración en otra carpeta autorizada y crear una rama desde su historia. No sustituir su `.git`, ni forzar una historia local inconexa sobre el remoto.
4. Copiar únicamente los archivos aprobados al clon de integración. Comparar diferencias, dependencias, finales de línea, migraciones y manifiestos vinculados al entorno. Las 41 migraciones revisadas usan LF; preservar sus bytes y SHA.
5. Mostrar la lista exacta de archivos del commit y revisar secretos. Usar selección explícita de rutas, nunca `git add .` a ciegas.
6. Crear commits pequeños por documentación, catálogo, inventario, compras o ventas, según el contenido real. Solicitar autorización antes del primer push.
7. Abrir pull request y validar antes de integrar en `main`. No eliminar la historia remota ni hacer force push.

El historial base local es independiente: la existencia de `main` local no confirma una rama remota. Si el remoto ya tiene historia, conservarlo e integrar los archivos revisados desde un clon de esa historia. No empujar automáticamente esta raíz local sobre una rama remota.

## Estrategia de ramas y versiones

- `main`: código estable y revisado; integración mediante PR.
- `feature/<funcionalidad>`: tareas acotadas; por ejemplo `feature/clientes-crud` o `feature/catalogos-auxiliares`.
- `fix/<problema>`: correcciones verificadas.
- Commits descriptivos: `docs: documentar estado real del catálogo`, `feat(clientes): registrar y editar clientes` o `fix(catalogo): ...`, únicamente si ese cambio existe.
- Etiqueta inicial `v0.1.0-base`: copia recuperable del código auditado, sin certificar configuración comercial completa. Las siguientes etiquetas estables requieren validación y aprobación.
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

La activación de categorías todavía no se ejecutó. Cuando se autorice: respaldar privadamente la caché de rutas y su SHA/ACL, reconstruir solo esa caché y comprobar las seis rutas y pantallas. Si falla, reponer exclusivamente el archivo respaldado y verificar el hash, sin rollback de datos ni limpieza general de cachés.

Las sesiones de producción están en MariaDB; un GET puede escribirlas o limpiarlas. La verificación HTTP necesita autorización compatible con ese comportamiento. No cambiar `.env` o el driver para eludir la restricción.
