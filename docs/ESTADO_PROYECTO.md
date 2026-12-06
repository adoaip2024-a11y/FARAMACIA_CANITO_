# Estado del proyecto y auditoría funcional

La auditoría inicial del **2026-12-05** revisó archivos, rutas, caché y evidencias existentes. Las primeras secciones registran las etapas completadas posteriormente.

## Etapa A: categorías

La rama local `feature/catalogos-clientes` incorpora la navegación **Catálogo → Categorías**. Los listados de Productos y Categorías comparten el menú, con la sección actual marcada. El listado y el formulario indican correctamente cuándo hay un solo producto asociado.

- **Pruebas acotadas:** 75 casos y 303 verificaciones aprobadas en SQLite en memoria, con cobertura de permisos, validación, duplicados, búsquedas, paginación y vínculos con productos.
- **Navegador:** 11 comprobaciones aprobadas en Chromium, en escritorio (1440 × 960) y móvil (390 × 844), con sesión real de un administrador ficticio sobre un SQLite desechable. Se comprobó el recorrido de alta, búsqueda, edición, desactivación y reactivación. El formulario de productos ofrece la categoría cuando vuelve a estar activa.
- **Permisos:** el visitante sin sesión se redirige al inicio de sesión, el vendedor recibe HTTP 403, la cuenta con empleado inactivo se rechaza y un POST sin CSRF recibe HTTP 419. La categoría vinculada conserva su producto y su protección contra eliminación.
- **Integridad:** la base desechable pasó `integrity_check` y `foreign_key_check`. El producto ficticio conservó el mismo identificador y categoría. Los 45 archivos protegidos coinciden con sus SHA-256. Las capturas y el informe están en `output/`, fuera de Git.

La activación aprobada del commit `78b8bcc` incorporó las seis rutas de Categorías a la caché activa de XAMPP. El listado, la búsqueda y el formulario de alta respondieron HTTP 200 con una sesión administrativa existente.

## Etapas B y C

La rama `feature/catalogos-farmaceuticos` incorpora la administración de formas farmacéuticas y unidades de medida. El menú de Catálogo enlaza a los cuatro listados cuando sus rutas están registradas.

- Formas farmacéuticas usa `forma_farmaceutica` con nombre obligatorio y descripción opcional. Unidades de medida usa `umedida` con nombre y sigla obligatorios.
- Cada catálogo permite listar, buscar, paginar, registrar y editar. Los listados muestran el número de productos asociados. Las ediciones conservan las claves primarias y los vínculos con productos.
- El servicio verifica duplicados dentro de una transacción con un bloqueo asesor por base y tabla. Como el esquema no tiene UNIQUE de nombre o sigla, la exclusión cubre los guardados que pasan por el servicio.
- Los formularios de productos consultan los valores actuales. Cuando falta un catálogo, el formulario enlaza a su pantalla de alta si la ruta está disponible.
- La regresión offline aprobó 262 pruebas con SQLite en memoria, incluida la creación de un producto con los tres catálogos y su unidad base. La validación en MariaDB necesita una base desechable autorizada.
- La caché de ensayo registra 63 rutas, incluidas cinco definiciones administrativas nuevas que se aplican a ambos catálogos. La caché activa de XAMPP conserva las 58 rutas de la etapa A. La activación requiere el procedimiento de respaldo y reemplazo de caché de `docs/RECUPERACION.md`.

## Conclusión operativa de la auditoría inicial

Las matrices siguientes reflejan la instalación antes de la activación de Categorías y del desarrollo de los otros dos catálogos.

No está demostrado que el sistema solo tenga implementado el registro de proveedores. Productos, compras, recepción, inventario y ventas tienen rutas, controladores, servicios, vistas y pruebas. Sin embargo, tener código no garantiza que sus requisitos estén configurados en la instalación activa.

Hallazgos confirmados:

1. **Categorías:** sus seis rutas administrativas existen en fuente y fueron validadas en una copia desechable, pero están ausentes de la caché actual. El botón del catálogo está condicionado a `Route::has`, por lo que queda oculto mientras esas rutas no estén activadas.
2. **Clientes:** existe modelo, búsqueda JSON y resolución del cliente genérico; no existen controlador, rutas ni vistas de un CRUD administrativo de clientes.
3. **Formas farmacéuticas y medidas:** existen modelos, relaciones y consultas JSON, pero no formularios para administrar esos catálogos.
4. **Productos:** el alta exige categoría, forma farmacéutica y medida existentes. El formulario solo ofrece los registros devueltos por los servicios. No permite crear esos catálogos desde el formulario.
5. **Presentaciones y operación comercial:** `config/presentaciones.php` tiene `entornos=[]`. La configuración privada cacheada revisada también tiene **cero entornos aprobados**. La clasificación devuelve NULL y compras/ventas rechazan o filtran las presentaciones sin una política válida.
6. **Instalación inicial:** `DatabaseSeeder` solo llama a `InitialAdministratorSeeder`; no prepara categorías, formas, medidas, ubicaciones ni tipos de pago.
7. **Verificación web:** la configuración utiliza sesiones y caché en base de datos. Un GET de una pantalla puede escribir en `sessions`; por ello la auditoría actual no visitó producción ni intentó autenticarse.

El respaldo histórico del 2026-12-04 09:16:48 mostraba cero categorías, formas, medidas, tipos de pago, posiciones, productos y clientes. **No es un recuento actual**: desde entonces el propietario ha utilizado el sistema. Solo sirve como evidencia de que la configuración comercial no venía incluida en ese respaldo.

Los proveedores pueden registrarse sin resolver las dependencias de productos. Esto explica parte de la diferencia observada. La causa exacta de un intento actual de alta de producto no se certificó: requiere ver el mensaje y comprobar catálogos en un entorno autorizado, sin suponer datos actuales de producción.

## Matriz de implementación

`Sí` significa que el componente fue localizado en código, no que se haya probado hoy contra producción.

| Funcionalidad | Rutas fuente | Controlador | Servicio | Vista |
|---|---|---|---|---|
| Alta de productos | GET `/catalogo/productos/nuevo`, POST `/catalogo/productos` | `ProductoController::create/store` | `ProductoAdministracionService`, `CatalogoAuxiliarService` | `catalogo/productos/form` |
| Edición de productos | GET `/{producto}/editar`, PATCH `/{producto}` bajo `/catalogo/productos` | `ProductoController::edit/update` | Administración, consultas e historial de producto | Mismo formulario en edición |
| Categorías: listado, alta, edición, estados y eliminación protegida | Seis rutas `/catalogo/categorias/administrar` | `CategoriaController` | `CategoriaAdministracionService` | `catalogo/categorias/index`, `form` |
| Alta y edición administrativa de clientes | **No existen** | **No existe `ClienteController`** | No hay servicio de administración | **No existen** |
| Consulta/selección de clientes en venta | GET `/ventas/clientes` | `VentaController::clientes` | `ClienteVentaService::buscar/resolver` | Selector dentro de `ventas/form` y JSON |
| Alta y edición de proveedores | GET/POST/PATCH bajo `/compras/proveedores` | `ProveedorController` | `ProveedorService` | `compras/proveedores/index`, `form`, `show` |
| Compras: listado, alta y detalle | GET `/compras`, GET `/compras/nueva`, POST `/compras`, GET `/{compra}` | `CompraController` | Registro, consulta e importes | `compras/index`, `form`, `show` |
| Recepción de compra | GET/POST `/compras/{compra}/recepcion` | `CompraController::recibir/confirmar` | `CompraRecepcionService` e inventario compartido | `compras/recepcion`, `lote-campos` |
| Inventario, lotes y movimientos | Consultas y POST específicos bajo `/inventario` | `InventarioController` | Consulta, matriz, movimientos, lotes y FIFO | `inventario/*` |
| Ventas y pagos | GET `/ventas`, `/ventas/nueva`, `/ventas/presentaciones`, POST `/ventas`, GET `/{venta}` | `VentaController` | Confirmación, consulta, pagos, cliente e inventario | `ventas/index`, `form`, `show` |
| Presentaciones adicionales | GET/POST/PATCH bajo `/catalogo/productos/{producto}/presentaciones` | `UnidadComercialController` | Administración, historial, conversión y política | `catalogo/unidades/form`, ficha del producto |
| Administración de formas farmacéuticas | **No hay rutas de escritura**; GET JSON `/catalogo/formas-farmaceuticas` | Solo `CatalogoAuxiliarController` para consulta | `CatalogoAuxiliarService` | **No hay CRUD** |
| Administración de medidas | **No hay rutas de escritura**; GET JSON `/catalogo/unidades-medida` | Solo consulta auxiliar | `CatalogoAuxiliarService` | **No hay CRUD** |

## Operación, menú, validaciones y disponibilidad

| Funcionalidad | Acceso en interfaz | ¿Permite la operación según código? | Validaciones y pruebas localizadas | Disponibilidad web actual comprobada |
|---|---|---|---|---|
| Alta de productos | Catálogo → Nuevo producto | Sí, si los catálogos requeridos existen; crea producto y base en una transacción | `GuardarProductoRequest`, servicio e historial; `ProductoAdministracionTest`, `CanitoFase4PersistenceTest` | Rutas presentes en caché; HTTP/guardado actual **no comprobados** |
| Edición de productos | Catálogo → ficha → Editar producto | Sí, con identidad histórica protegida; no altera unidad base ni factores | Mismos componentes; `ProductoHistorialTest` | Ruta presente; necesita un producto y prueba autorizada |
| Categorías | Botón Categorías en el catálogo condicionado a existencia de ruta | Sí en la implementación y pruebas de copia; estado y eliminación protegidos | Requests, servicio transaccional y bloqueo asesor; `CategoriaAdministracionTest`, `CategoriaMariaDbTest` | **No activado en caché** |
| CRUD de clientes | No aparece | **No implementado** | No hay request ni pruebas de CRUD; el modelo/factory no los sustituyen | **No disponible** |
| Buscar/seleccionar clientes | Buscador de Nueva venta | Sí; el genérico se resuelve al confirmar, no es una pantalla de registro | `ClienteVentaService`, `ConfirmarVentaRequest`, pruebas de ventas | GET JSON presente en caché; datos actuales no consultados |
| Proveedores | Compras → Proveedores → Nuevo/Editar | Sí; no necesita los catálogos farmacéuticos | `GuardarProveedorRequest`, `ProveedorService`, `ComprasHttpTest`, persistencia fase 7 | Rutas presentes; propietario informa que el registro funciona, no se repitió |
| Crear compra | Compras → Nueva compra | Sí, pero necesita proveedor y presentación comprable clasificada; BORRADOR no mueve stock | `GuardarCompraRequest`, `CompraRegistroService`, pruebas de compras | Rutas presentes; política cacheada sin aprobaciones impide ofrecer presentaciones válidas |
| Recibir compra | Detalle de compra BORRADOR → recepción completa | Sí; exige todos los detalles/lotes, producto correcto y ubicación; sin parciales | `RecibirCompraRequest`, recepción e inventario; persistencia fase 7 | Rutas presentes; necesita compra y configuración previas; no se confirmó recepción real |
| Inventario | Panel Inventario, ficha de producto, lotes e historial | Sí; matriz, entradas/salidas y aperturas documentadas | Requests de inventario y lotes; `InventarioHttpTest`, reglas/FIFO y persistencia fase 6 | Rutas presentes; stock y datos actuales no consultados |
| Ventas/pagos | Ventas → Nueva venta; carrito y pago | Sí, si hay presentación clasificada, stock vigente y catálogo de pagos válido | `ConfirmarVentaRequest`, servicios; `VentasHttpTest`, `VentaReglasTest`, `VentaFefoTest`, persistencia fase 8 | Rutas presentes; política cacheada vacía bloquea clasificación; pagos/stock actuales no consultados |
| Presentaciones | Ficha de producto → Nueva/Editar presentación | Alta inactiva; habilitación solo con política, matriz y reglas válidas | `GuardarUnidadComercialRequest`, servicios; pruebas de unidad comercial y persistencia fase 5 | Rutas presentes; no hay aprobaciones de política en la configuración revisada |
| Formas/medidas | Se seleccionan en productos | Consulta sí; alta/edición web no | Consultas auxiliares, `CatalogoAuxiliarLecturaTest`, `CatalogoAuxiliarConsultasTest` | JSON presente; **administración no disponible** |

El precio, la clasificación, la habilitación comercial y el stock no son equivalentes. Un producto registrado puede ser visible y todavía no estar disponible para comprar o vender.

## Los cinco paneles

La navegación compartida está en `resources/views/components/admin-header.blade.php`:

| Panel | Destino | Estado inspeccionado |
|---|---|---|
| Panel | `/dashboard` | Ruta cacheada y vista de cuenta. No es un panel de configuración de catálogos ni de estadísticas comerciales |
| Catálogo | `/catalogo/productos` | Listado, filtros, botón Nuevo producto y enlaces a ficha/presentaciones. Categorías se oculta por la caché pendiente |
| Inventario | `/inventario` | Listado y acceso a ficha, lotes e historial |
| Compras | `/compras` | Proveedores como acceso secundario y Nueva compra; recepción desde el detalle |
| Ventas | `/ventas` | Listado, Nueva venta, carrito y pagos; selector de clientes sin CRUD |

No existe una entrada principal Clientes, Formas farmacéuticas o Medidas. No se certificó navegación HTTP en vivo en esta revisión: se verificaron enlaces, vistas y caché sin visitar producción.

## Rutas fuente frente a caché

Artisan `route:list --json --except-vendor` se ejecutó en un proceso de pruebas aislado, con SQLite en memoria y cachés de producción deshabilitadas solo para ese proceso: 55 rutas. La lectura del archivo de caché, sin arrancar Laravel ni SQL, identificó 52 entradas.

Las seis diferencias de negocio son `catalogo.categorias.admin.index/create/store/edit/update/destroy`. Las tres entradas solo de caché corresponden a infraestructura (`up`, `storage.local`, `storage.local.upload`) filtrada por el listado aislado; no son tres CRUD faltantes.

La activación de categorías se detuvo antes de modificar la caché porque la verificación HTTP implicaba escrituras técnicas de sesión, incompatibles con la restricción vigente. No se ha recibido una autorización que permita considerar esa activación concluida.

## Evidencias anteriores, sin repetir escrituras

- El informe `categorias_pruebas_20261204.xml` documenta 196 pruebas, 1039 verificaciones y cero fallos/errores; no se ejecutó de nuevo en esta auditoría.
- La validación real de categorías conserva 11 escenarios PASSED en una base nueva de 3317, 59 registros heredados intactos y 17 sintéticos. Es evidencia de la copia, no de uso de categorías en producción.
- Existen casos e informes de persistencia de fases 4–9 para productos, presentaciones, inventario, compras, ventas e integración. No sustituir sus resultados por una afirmación de operación comercial configurada hoy.
- Los archivos de `output/` contienen evidencias locales: tratarlos como privados y no subirlos por defecto.

Se leyeron los informes anteriores, sin ejecutar sus casos:

| Evidencia | Escenarios registrados | Resultado del informe |
|---|---|---|
| Fase 4, producto/base | 10 | PASSED |
| Fase 5, presentaciones | 14 | PASSED |
| Fase 6, inventario | 15 | PASSED |
| Fase 7, compras | 13 | PASSED |
| Fase 8, ventas | 20 | PASSED |
| Fase 9, integración y cierre | 17 | PASSED |

Estos escenarios pueden solaparse; no se presentan como un nuevo total de pruebas independientes ni como pruebas de hoy.

## Plan priorizado para poder utilizar el sistema

### P0. Asegurar continuidad en GitHub

La base `v0.1.0-base` está publicada en `main` del repositorio privado de GitHub. Los cambios de la Etapa A se preparan en la rama local `feature/catalogos-clientes` y se revisan antes de publicar o integrar.

### P1. Productos

1. Revisar el intento concreto de alta y sus mensajes en un entorno autorizado, sin reescribir el módulo existente.
2. Comprobar catálogos requeridos, navegación, campos y base explícita. P1 depende de completar P3/P4 para un recorrido de registro utilizable.
3. Validar alta y edición en copia independiente con los catálogos reales de ese entorno; comprobar unidad base única y protección del historial.
4. Autorizar separadamente la verificación web local, considerando sesiones. No guardar productos sintéticos en producción.

### P2. Clientes

Diseñar y autorizar un CRUD administrativo sobre `cliente` existente: nombre, apellido, CI, teléfono y dirección según nulabilidad/UNIQUE aprobados. Conservar ventas y el cliente reservado. No añadir estado ni otros campos que la tabla no tiene, ni confundir el buscador de ventas con administración. Crear pruebas de validación, autorización, duplicados cuando corresponda e historial; no incluir eliminación física por defecto.

### P3. Categorías

La navegación, el texto de cantidad y los flujos web están verificados en la rama de la Etapa A. Para habilitar su uso en XAMPP queda pendiente incorporar el cambio aprobado y activar las seis rutas con respaldo de la caché. La comprobación web en producción requiere decidir cómo tratar las escrituras de sesión.

### P4. Formas farmacéuticas y medidas

Autorizar sus pantallas administrativas usando las columnas actuales. No añadir un campo estado inexistente. Definir duplicados, nombres/siglas, edición e historial y cargar datos comerciales aprobados. Evitar inferir envases a partir de nombres. Son dependencias necesarias para dar de alta productos; no rellenar automáticamente con IDs de las pruebas.

### P5. Proveedores

Conservar el flujo implementado. Comprobar nombre/NIT y datos opcionales, enlaces de edición y duplicados. No incorporarlos al formulario de producto ni introducir pagos a proveedores no aprobados.

### P6. Compras y recepción

Antes del recorrido completo, definir y aprobar la política comercial por producto/presentación del entorno real y completar la matriz necesaria. Resolver ubicaciones requeridas (`estante/fila/posicion`) sin inventar registros o modificar la estructura. Verificar borrador, recepción completa, lotes, vencimiento, cuadre financiero, trazabilidad e idempotencia en copia.

### P7. Inventario

Validar consultas, matriz y entradas sobre las presentaciones aprobadas. Comprobar cantidades físicas/base, lotes, vencimientos, stock no negativo, aperturas, concurrencia y conservación histórica. No generar movimientos de prueba sobre existencias reales.

### P8. Ventas y pagos

Configurar de forma autorizada Efectivo y QR, sus estados y la política de venta. Verificar stock real del entorno de pruebas, FEFO, selección de clientes, aperturas, pagos mixtos, importes exactos, concurrencia y reintentos. La implementación QR registra monto y referencia; no existe evidencia de conciliación bancaria automática. No añadir crédito o pagos parciales.

### Aceptación y cierre

Cada tarea necesita: rama/commit identificables, revisión de diff y secretos, pruebas acotadas, evidencia del entorno y una decisión explícita de activación. Solo después de validar el ciclo completo y aprobar su apertura se puede declarar el sistema comercialmente operativo. No se aplicó ninguna de estas correcciones en esta primera auditoría.
