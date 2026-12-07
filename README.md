# Farmacia Canito

Sistema para gestionar una farmacia con un solo local. Reúne el catálogo de productos y presentaciones, las compras y recepciones, el inventario por lote y las ventas con sus pagos. La trazabilidad abarca desde el documento del proveedor hasta el movimiento que descuenta existencias al vender.

El repositorio oficial es [adoaip2024-a11y/FARAMACIA_CANITO_](https://github.com/adoaip2024-a11y/FARAMACIA_CANITO_). `main` conserva la base `v0.1.0-base` (`d263c0f`). El avance `v0.2.0-catalogos` reúne Categorías, Formas farmacéuticas y Unidades de medida, con `b1ec23a` como último commit funcional y la documentación de continuidad en `feature/catalogos-farmaceuticos`. La publicación de estas referencias requiere verificar que el repositorio de destino sea privado.

## Iniciar la instalación existente

1. En Windows, abre el Panel de Control de XAMPP e inicia Apache y MySQL si están detenidos. La instalación usa los servicios originales de XAMPP en los puertos 80 y 3306.
2. Abre [Farmacia Canito](http://127.0.0.1/farmacia/public/login) e inicia sesión con tu cuenta administrativa. El directorio de esta instalación es `D:\xampp\htdocs\farmacia`. La aplicación comprueba que usuario, empleado y rol estén activos.
3. En **Catálogo**, abre **Categorías**, **Formas farmacéuticas** o **Unidades de medida**. Para registrar un producto, completa esos catálogos y abre **Productos → Nuevo producto**. El alta exige categoría activa, forma, medida y la definición de una unidad base.
4. Si Apache o MariaDB presentan un error, registra el servicio y el mensaje e identifica la instancia antes de actuar. Si Farmacia devuelve HTTP 503, comprueba si existe un mantenimiento autorizado y consulta [Recuperación](docs/RECUPERACION.md).

La caché activa de XAMPP se verificó con **63 rutas** y el commit funcional `b1ec23a`. Categorías se comprobó con una sesión administrativa. Formas, medidas y el alta de producto se probaron con persistencia en una base desechable y se verificaron las vistas activas con consultas de lectura. La última visita desde el navegador habitual llegó al login. Queda pendiente el recorrido autenticado de esos formularios con el propietario. Consulta [Estado del proyecto](docs/ESTADO_PROYECTO.md) para distinguir la activación de la operación comercial completa.

## Arquitectura y datos

- Laravel **13.38.0** y PHP **8.3** en la instalación verificada. Vistas Blade, JavaScript y CSS compilados con Vite 8 y Tailwind 4.
- MariaDB **10.11.16**. El esquema validado contiene **37 tablas**, **37 PK**, **42 FK**, **27 UNIQUE** además de las PK y **118 CHECK**. El historial conserva **41 migraciones**.
- La existencia se controla por lote y presentación. La unidad base tiene factor 1. El código de barras y el precio de venta pertenecen a `unidad_comercial`. El costo de adquisición se registra en `detalle_compra`.
- Compras recibe mercancía de forma completa en una operación transaccional. Ventas asigna por FEFO, comprueba elegibilidad comercial y registra los pagos y las salidas en una transacción. Las reglas detalladas están en la documentación técnica.

| Documento | Contenido |
|---|---|
| [AGENTS.md](AGENTS.md) | Alcance, seguridad y punto de partida para otro asistente |
| [Arquitectura](docs/ARQUITECTURA.md) | Capas, módulos, rutas, servicios y despliegue |
| [Estado del proyecto](docs/ESTADO_PROYECTO.md) | Implementación, evidencias, pendientes y criterios de aceptación |
| [Decisiones técnicas](docs/DECISIONES_TECNICAS.md) | Reglas de negocio que se deben conservar |
| [Base de datos](docs/BASE_DE_DATOS.md) | Diccionario de las 37 tablas y sus relaciones |
| [Recuperación](docs/RECUPERACION.md) | Versionado, verificación del remoto, reversión y respaldos |

## Continuar con otro asistente

Lee primero `AGENTS.md`. Si ya tienes el repositorio local, trabaja con sus ramas en el directorio autorizado. Desde otro equipo, cuando la etiqueta esté disponible y tengas acceso al repositorio privado, autentícate con Git Credential Manager y usa una carpeta de desarrollo separada de cualquier instalación en uso.

```powershell
git clone https://github.com/adoaip2024-a11y/FARAMACIA_CANITO_.git Farmacia-Canito-dev
Set-Location Farmacia-Canito-dev
git switch -c feature/mejoras-productos v0.2.0-catalogos
git status --short --branch
```

`feature/mejoras-productos` es un ejemplo para la siguiente tarea autorizada. Las ramas `feature/catalogos-clientes` y `feature/catalogos-farmaceuticos` conservan la historia funcional. La rama `main` se integra mediante un PR revisado.

En el clon de desarrollo, con PHP 8.3, Composer y Node disponibles, instala las dependencias sin ejecutar sus scripts de configuración:

```powershell
composer install --no-scripts --no-interaction
pnpm install --frozen-lockfile --ignore-scripts
```

Las versiones de Node y pnpm observadas en XAMPP fueron **24.22.3** y **11.25.0**. Usa los archivos de bloqueo. Para compilar en el clon cuando sea necesario, ejecuta `pnpm run build`. `public/build`, `vendor` y `node_modules` se generan localmente.

El arranque web actual está adaptado a Windows/XAMPP y requiere un perfil de conexión privado que permanece fuera del repositorio. Un clon sirve para leer el código y ejecutar pruebas aisladas. Para iniciar Laravel desde el navegador en otro equipo se necesita configurar y aprobar un perfil de desarrollo independiente. Mantén los archivos y datos de producción fuera del clon.

## Pruebas y cambios

- Usa PHPUnit con el entorno `testing` y SQLite en memoria para pruebas ordinarias. Comprueba `phpunit.xml` y la configuración efectiva antes de ejecutarlas. Los casos de persistencia en MariaDB requieren una base desechable autorizada.
- Para recorridos completos sin MariaDB, `tests/EsquemaCanitoSqlite.php` crea en SQLite en memoria las 28 tablas de `docs/BASE_DE_DATOS.md` con sus claves, UNIQUE, claves foráneas y CHECK, con enteros nativos como en producción. Lo usan el login, el panel, el administrador inicial y `FlujoCompraVentaSqliteTest` (compra, recepción y venta). No reemplaza las pruebas en MariaDB ni toca las migraciones.
- `composer setup` puede generar una clave, migrar y sembrar. `composer test` limpia la caché de configuración. Ejecuta la prueba específica con PHPUnit en el entorno aislado. Conserva las **41 migraciones** y prepara las activaciones de rutas como operaciones autorizadas aparte.
- Antes de cada commit revisa el diff. Mantén fuera de Git `.env`, credenciales, respaldos, bases reales, sesiones, logs, DPAPI, dependencias y temporales.
- Recupera código mediante `git revert` en una rama revisada. La base de datos y la caché activa requieren los respaldos y procedimientos de [Recuperación](docs/RECUPERACION.md).
