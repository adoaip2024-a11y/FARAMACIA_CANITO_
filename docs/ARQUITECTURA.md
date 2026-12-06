# Arquitectura de Farmacia Canito

Revisión al 2026-12-06. Aplicación monolítica Blade para una farmacia y un local con Laravel 13.38.0, PHP 8.3 y MariaDB 10.11.16 en el entorno verificado.

## Capas y recorrido de una petición

`routes/web.php` → middleware `web/auth/active.account/administrator` → FormRequest → controlador → servicio → Eloquent o Query Builder → Blade o JSON.

- `app/Models`: nombres físicos y PK explícitos; los modelos del negocio generalmente no utilizan timestamps de Laravel.
- `app/Http/Requests`: autorización, reglas de entrada y normalización. La comprobación del servicio vuelve a proteger las invariantes y la concurrencia.
- `app/Services`: consultas y operaciones transaccionales. No reproducir conversiones o movimientos dentro de los controladores.
- `resources/views`: vistas Blade; componentes compartidos en `components/`, navegación común `admin-header`.
- `resources/js/app.js` y `resources/css/app.css`: fuente de interacción y estilo, compilada con Vite. `public/build` es un resultado generado.
- `app/Support`: conversión estructural de CHECK, controles de adecuación, ejecución y perfiles de conexión. Incluye auxiliares de pruebas, no nuevas entidades conceptuales.
- `database/canito_schema.php`: definición física aprobada, 28 tablas del negocio y restricciones. `retained_columns` documenta columnas conservadas de instalaciones anteriores.
- `database/migrations`: 41 archivos existentes, incluidas las tres migraciones originales de Laravel y las 12 etapas de adecuación ya validadas. No modificarlos.
- `tests`: pruebas unitarias, funcionales aisladas y casos que solo habilitan los ejecutores privados de persistencia.

## Módulos

| Módulo | Controladores | Servicios principales | Vistas |
|---|---|---|---|
| Acceso y panel | `Auth/AuthenticatedSessionController`, `DashboardController` | Autenticación Laravel y `LoginRequest`; modelo `User` | `auth/login`, `dashboard` |
| Productos | `ProductoController` | `ProductoConsultaService`, `ProductoAdministracionService`, `ProductoHistorialService` | `catalogo/productos/*` |
| Catálogos consultables | `CatalogoAuxiliarController` | `CatalogoAuxiliarService` | Respuestas JSON; se consumen también desde formularios |
| Categorías | `CategoriaController` | `CategoriaAdministracionService` | `catalogo/categorias/*` |
| Formas farmacéuticas y unidades de medida | `CatalogoFarmaceuticoController` | `CatalogoFarmaceuticoAdministracionService` | `catalogo/auxiliares/*` |
| Presentaciones | `UnidadComercialController` | `UnidadComercialAdministracionService`, `UnidadComercialHistorialService`, `ConversionPresentacionService`, `PoliticaPresentacionService` | `catalogo/unidades/form` y ficha del producto |
| Proveedores | `ProveedorController` | `ProveedorService` | `compras/proveedores/*` |
| Compras y recepción | `CompraController` | `CompraRegistroService`, `CompraRecepcionService`, `CompraConsultaService`, `ImporteCompraService` | `compras/*` |
| Inventario | `InventarioController` | `InventarioConsultaService`, `InventarioMatrizService`, `InventarioMovimientoService`, `InventarioFifoService`, `LoteRegistroService` | `inventario/*` |
| Ventas y pagos | `VentaController` | `VentaConfirmacionService`, `VentaConsultaService`, `VentaPagoService`, `ClienteVentaService` | `ventas/*` |

La administración de formas y medidas comparte cinco definiciones bajo `/catalogo/{catalogo}/administrar`. Solo admite `formas-farmaceuticas` y `unidades-medida`. Los formularios usan `CatalogoAuxiliarService` para consultar formas, medidas y categorías. El selector de clientes vive en Ventas y su administración está pendiente. Proveedores pertenece a Compras.

## Flujos transaccionales

```mermaid
flowchart TD
    A[Producto y unidad base] --> B[Presentaciones adicionales inactivas]
    B --> C[Política aprobada y matriz completa]
    C --> D[Habilitación comercial explícita]
    D --> E[Compra BORRADOR y detalles]
    E --> F[Recepción completa en una transacción]
    F --> G[Lotes y matriz de existencias]
    G --> H[Movimiento COMPRA y saldos]
    H --> I[Venta y asignación FEFO]
    I --> J[Aperturas necesarias y salida VENTA]
    J --> K[Pagos completos y confirmación atómica]
```

La compra en borrador queda pendiente de recepción y mantiene el inventario. La recepción reutiliza matriz, conversiones y movimientos. La venta confirma inventario, distribución por lote y pagos dentro de una transacción. Las claves y los documentos únicos permiten comprobar reintentos. Una venta genera un movimiento principal de salida y conserva las aperturas en movimientos independientes.

El precio de venta está en `unidad_comercial.precio_venta` y Ventas lo toma de la presentación elegida. El costo de adquisición se guarda en `detalle_compra.costo_unitario` por presentación comprada. La habilitación comercial requiere política aprobada para el entorno y matriz completa. El flujo existente de estos campos está pendiente de una revisión de usabilidad y de un recorrido autenticado con el propietario.

## Conexiones y despliegue

El bootstrap existente instala `CanitoProductionApplicationProfile`, que carga un perfil privado fuera del directorio web y fija la conexión `canito_application` a la instalación local. La caché de configuración también es privada. **No versionar esos archivos ni copiar sus credenciales.**

El acceso local se protege mediante las reglas `.htaccess` existentes y una barrera cuyo marcador reside fuera del proyecto. No modificar estos mecanismos para habilitar rutas. Las sesiones y la caché usan base de datos en la configuración revisada; incluso una visita GET puede escribir metadatos de sesión.

Los auxiliares de 3317 crean una aplicación temporal aislada y comprueban identidad y destino antes de operaciones autorizadas. Esos ejecutores no son una configuración genérica de desarrollo: contienen rutas, nombres de copias, verificaciones y etapas específicas del equipo actual.

## Límites de portabilidad

- Rutas Windows y archivos privados requeridos por el perfil; una instalación nueva necesita un diseño de perfil independiente aprobado.
- Manifiestos SHA y evidencias vinculados al entorno local. No regenerarlos ciegamente después de clonar.
- Catálogos y política comercial no se inicializan mediante el seeder general: este solo invoca al administrador inicial.
- Probar, implementar, activar rutas y habilitar operación comercial son trabajos separados.
