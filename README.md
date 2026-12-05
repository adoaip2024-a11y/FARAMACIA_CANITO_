# Farmacia Canito

Sistema local de una farmacia y un local, desarrollado con Laravel, PHP y MariaDB. Este documento refleja la revisión del **5 de diciembre de 2026**; no acredita una nueva prueba sobre datos de producción.

Repositorio central indicado por el propietario: [adoaip2024-a11y/FARAMACIA_CANITO_](https://github.com/adoaip2024-a11y/FARAMACIA_CANITO_). Se conserva exactamente ese nombre. La versión base local usa la rama `main` y la etiqueta `v0.1.0-base`. `origin` está configurado; la autenticación y el historial remoto siguen pendientes de comprobar. **No se ha publicado en GitHub.**

## Antes de continuar

1. Leer `AGENTS.md` y los documentos de `docs/`.
2. Diferenciar código implementado, rutas activadas y operación comercial configurada. Son estados diferentes.
3. No ejecutar comandos de instalación, migración, seed, caché o pruebas contra producción por iniciativa propia.
4. No copiar credenciales, respaldos, sesiones, logs ni evidencias privadas al repositorio.

## Documentación

- [Arquitectura](docs/ARQUITECTURA.md): capas, módulos y dependencias.
- [Estado y auditoría funcional](docs/ESTADO_PROYECTO.md): matriz de funcionalidades, pruebas y plan priorizado.
- [Decisiones técnicas](docs/DECISIONES_TECNICAS.md): reglas aprobadas que deben preservarse.
- [Base de datos](docs/BASE_DE_DATOS.md): 37 tablas, atributos y relaciones del esquema validado.
- [Recuperación y versionado](docs/RECUPERACION.md): GitHub, exclusiones, reversión y recuperación de datos.

## Entorno y versiones verificadas

- PHP 8.3; Laravel instalado **13.38.0** y PHPUnit **12.5.40**.
- MariaDB validada **10.11.16**.
- Node local observado **24.22.3** y pnpm **11.25.0**; conservar `pnpm-lock.yaml` y revisar compatibilidad antes de instalar en otro equipo.
- Blade, JavaScript y CSS compilados mediante Vite 8 y Tailwind 4, según `package.json`.
- Los requisitos de `composer.json` son rangos; `composer.lock` conserva las versiones PHP exactas.

## Instalación segura en otro entorno

El arranque actual está adaptado a XAMPP en Windows y a un perfil privado fuera del directorio web. **Clonar los archivos todavía no garantiza un arranque portable.** `CanitoProductionApplicationProfile` fija el servidor local de producción y rechaza perfiles alternativos. Su adaptación para desarrollo requiere una tarea aprobada; no sustituirlo por credenciales reales compartidas.

Antes de instalar: confirmar la URL y acceso de GitHub, una rama de trabajo y un entorno independiente. No instalar sobre `D:\xampp\htdocs\farmacia` ni sobre una base existente sin aprobación.

En un clon nuevo y aislado, solo después de revisar la rama:

```powershell
composer install --no-scripts --no-interaction
pnpm install --frozen-lockfile --ignore-scripts
```

Estos comandos preparan dependencias; **no inicializan el sistema ni la base**. Revisar separadamente el perfil aislado, las extensiones PHP, las credenciales locales y la ejecución autorizada de scripts de instalación. No copiar `.env` ni los perfiles privados de XAMPP al clon.

La plantilla y el seeder inicial contienen datos ficticios, no las credenciales ni los datos del administrador real. El seeder no debe ejecutarse sobre una instalación existente. Los informes operativos, el manifiesto de archivos privados y los respaldos permanecen fuera de Git; algunos auxiliares de operación los requieren como entradas locales verificadas.

Para compilar recursos, una vez preparado el entorno independiente:

```powershell
pnpm run build
```

`public/build` se genera: no equivale al código fuente ni debe copiarse desde evidencias privadas.

### Comandos que requieren revisión previa

- `composer setup` ejecuta, entre otras acciones, `key:generate` y `migrate --seed --force`.
- `composer test` ejecuta primero `config:clear`.
- `composer install` sin `--no-scripts` puede ejecutar Artisan durante `post-autoload-dump`.
- No ejecutar `migrate`, `migrate:fresh`, `db:seed`, `rollback`, `route:cache`, `config:clear` o `optimize:clear` por rutina en la instalación actual.
- Las 41 migraciones existentes y los archivos protegidos deben conservar sus bytes y verificaciones; no reformatearlos.

## Ejecución local existente

URL configurada: `http://localhost/farmacia/public/login`. Las operaciones son administrativas; se requiere usuario, empleado y rol activos. El acceso HTTP local escribe metadatos normales de sesión porque el driver es `database`; por ello no se debe visitar la aplicación durante una auditoría que prohíba todas las escrituras SQL.

No iniciar el puerto 8000 ni modificar servicios, firewall o configuración de XAMPP sin autorización. No se comprobó HTTP de producción en esta auditoría.

## Pruebas

Las pruebas ordinarias usan PHPUnit y SQLite temporal. Los ejecutores de persistencia son otra categoría: exigen autorización, una base nueva y la identidad de MariaDB 3317 con `read_only=1`. Nunca ejecutar esos auxiliares simplemente para comprobar que el clon funciona.

Después de revisar `phpunit.xml`, el perfil y las restricciones vigentes, ejecutar solo los archivos relevantes, por ejemplo:

```powershell
php vendor/phpunit/phpunit/phpunit --do-not-cache-result tests/Unit/CategoriaConsultasTest.php
```

Esta auditoría solo listó rutas mediante un proceso aislado de Artisan; no repitió suites con escrituras. Las evidencias anteriores se identifican en el estado del proyecto.

## Módulos y pendientes principales

Existen código y pantallas de productos, presentaciones, inventario, proveedores, compras/recepción y ventas/pagos. Clientes tiene búsqueda y selección, **no CRUD completo**. Categorías tiene administración implementada y validada en una copia, pero sus seis rutas no están en la caché activa. Formas farmacéuticas y medidas tienen consultas JSON y modelos, **no formularios de administración**.

La política de presentaciones no tiene entornos aprobados en el código ni en la configuración cacheada revisada. Esto bloquea la clasificación necesaria para compras y ventas. No habilitar presentaciones indiscriminadamente para superar ese control.

Consultar la auditoría detallada antes de declarar un módulo disponible para operar.

## Publicación y recuperación

La base recuperable local se identifica mediante `main` y `v0.1.0-base`; esta etiqueta no certifica la configuración comercial ni una publicación remota. Continuar en ramas `feature/<funcionalidad>`, con pull requests y tags de versiones verificadas. No ejecutar `git add .`, force push ni borrados de historial. Antes de publicar, autenticar GitHub, revisar su historial y obtener autorización para el inventario que se enviará. Si existe historia remota diferente, integrarla en un clon separado sin sobrescribirla.

Un revert de código no revierte datos ni operaciones DDL. Ver `docs/RECUPERACION.md`.
