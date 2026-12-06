# Base de datos y relaciones

Diccionario generado a partir de los metadatos de la copia validada de MariaDB 10.11.16 del 2026-12-04. El cierre documental del 2026-12-06 conserva ese esquema e incorpora el mapa de módulos para continuidad. Los metadatos describen la estructura y las restricciones.

## Esquema de referencia

- 28 tablas del negocio y nueve auxiliares de Laravel: 37 tablas físicas.
- 37 claves primarias, 42 claves foráneas, 25 UNIQUE del negocio más dos de Laravel y 118 CHECK.
- 41 migraciones existentes. Las tres originales de Laravel se conservan.
- Fuente de diseño aprobada: `database/canito_schema.php`; fuente física para esta descripción: metadatos de la copia de validación. Una instalación futura debe comprobar su esquema real antes de operar.
- Nombres físicos en minúsculas/snake_case, incluyendo `detalle_venta` y `detalle_venta_lote`.
- `usuario.remember_token` es una columna conservada de la instalación, aunque la autenticación no la utiliza. No eliminarla por confundirla con un atributo nuevo.
- `users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` y `migrations` son auxiliares de Laravel. La autenticación del negocio usa `usuario`.

| Grupo | Tablas del negocio |
|---|---|
| Acceso (3) | `usuario`, `empleado`, `rol` |
| Catálogo (5) | `categoria`, `forma_farmaceutica`, `umedida`, `producto`, `unidad_comercial` |
| Abastecimiento (3) | `proveedor`, `compra`, `detalle_compra` |
| Ubicaciones (3) | `estante`, `fila`, `posicion` |
| Inventario (8) | `lote`, `existencia_presentacion`, `movimiento_presentacion`, `detalle_movimiento_presentacion`, `nota_ingreso`, `detalle_ingreso`, `nota_egreso`, `detalle_egreso` |
| Venta y pagos (6) | `cliente`, `venta`, `detalle_venta`, `detalle_venta_lote`, `tipo_pago`, `detalle_pago` |

El inventario de las 41 migraciones está en `database/migrations/`. `database/canito_schema.php` conserva la definición aprobada y lista las migraciones previas y los pasos de adecuación. Los módulos nuevos deben reutilizar el esquema y sus relaciones sin modificar la historia validada.

## Relaciones principales

```mermaid
erDiagram
    categoria ||--o{ producto : clasifica
    forma_farmaceutica ||--o{ producto : define_forma
    umedida ||--o{ producto : expresa_medida
    producto ||--o{ unidad_comercial : presenta
    producto ||--o{ lote : identifica
    proveedor ||--o{ compra : provee
    compra ||--o{ detalle_compra : contiene
    detalle_compra |o--o{ lote : origina_compra
    lote ||--o{ existencia_presentacion : distribuye
    unidad_comercial ||--o{ existencia_presentacion : identifica_envase
    cliente ||--o{ venta : recibe
    venta ||--o{ detalle_venta : contiene
    detalle_venta ||--o{ detalle_venta_lote : asigna
    lote ||--o{ detalle_venta_lote : abastece
    movimiento_presentacion ||--o{ detalle_movimiento_presentacion : documenta
    existencia_presentacion ||--o{ detalle_movimiento_presentacion : afecta
```

Este diagrama resume conexiones; el listado de FK por tabla que sigue es el inventario completo. Las FK compuestas incluyen varias columnas en una sola relación y cuentan como una FK.

## Cardinalidades y límites de la base

Una FK obligatoria vincula cada hijo con un padre; una FK con columnas opcionales permite ausencia de esa relación. Normalmente un padre puede tener cero o muchos hijos; un UNIQUE sobre la FK reduce esa multiplicidad. Las operaciones confirmadas que requieren detalles 1..* se validan en transacciones Laravel: una FK por sí sola no obliga al padre a tener hijos.

El UNIQUE de `producto_base_unico` impide más de una unidad base, pero no exige por sí solo que exista una. El registro transaccional de producto/base garantiza la existencia desde la aplicación. Varias presentaciones pueden tener factor 1 si solo una tiene `es_unidad_base=1`.

Los ciclos de fraccionamiento, la política comercial, el origen único documentado del lote, el cuadre financiero, los signos/correspondencia de movimientos, los totales entre tablas y la prevención de doble contabilización requieren servicios Laravel además de FK/CHECK. No atribuir a un CHECK agregado capacidades que no posee.

## Diccionario físico

`NULL` identifica nulabilidad. La columna de DEFAULT reproduce los metadatos SQL; «sin valor» significa que no se registró un valor predeterminado. `STORED GENERATED` identifica una expresión calculada y almacenada, no un campo de entrada de formularios.

### cache (auxiliar Laravel)

PK: `key`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `key` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `value` | `mediumtext` | NO | sin valor | utf8mb4_unicode_ci |
| `expiration` | `bigint(20)` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### cache_locks (auxiliar Laravel)

PK: `key`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `key` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `owner` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `expiration` | `bigint(20)` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### categoria (negocio)

PK: `id_categoria`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_categoria` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK:

- **ck_cat_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0
- **ck_cat_estado**: char_length(trim(`estado`)) > 0
- **ck_cat_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_cat_nombre**: char_length(trim(`nombre`)) > 0

### cliente (negocio)

PK: `id_cliente`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_cliente` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `apellido` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `ci` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `telefono` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `direccion` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |

- UNIQUE `uq_cli_ci` (`ci`).

FK: ninguna.

CHECK:

- **ck_cli_apellido**: `apellido` is null or char_length(trim(`apellido`)) > 0
- **ck_cli_ci**: `ci` is null or char_length(trim(`ci`)) > 0
- **ck_cli_direccion**: `direccion` is null or char_length(trim(`direccion`)) > 0
- **ck_cli_nombre**: char_length(trim(`nombre`)) > 0
- **ck_cli_telefono**: `telefono` is null or char_length(trim(`telefono`)) > 0

### compra (negocio)

PK: `id_compra`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_compra` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `fecha` | `date` | NO | sin valor |  |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `monto_total` | `decimal(18,4)` | NO | sin valor |  |
| `nro_documento` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `id_usuario` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_proveedor` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_compra_documento` (`id_proveedor`, `nro_documento`).

- FK `compra_id_proveedor_foreign`: (`id_proveedor`) → `proveedor` (`id_proveedor`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `compra_id_usuario_foreign`: (`id_usuario`) → `usuario` (`id_usuario`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_compra_estado**: char_length(trim(`estado`)) > 0
- **ck_compra_estado_valido**: cast(`estado` as char charset binary) in ('BORRADOR','CONFIRMADA','CANCELADA')
- **ck_compra_monto_total**: `monto_total` >= 0
- **ck_compra_nro_documento**: char_length(trim(`nro_documento`)) > 0

### detalle_compra (negocio)

PK: `id_detalle_compra`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_compra` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20) unsigned` | NO | sin valor |  |
| `costo_unitario` | `decimal(18,4)` | NO | sin valor |  |
| `subtotal` | `decimal(18,4)` | NO | sin valor |  |
| `id_compra` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_unidad_comercial` | `bigint(20) unsigned` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

- FK `detalle_compra_id_compra_foreign`: (`id_compra`) → `compra` (`id_compra`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `detalle_compra_id_unidad_comercial_foreign`: (`id_unidad_comercial`) → `unidad_comercial` (`id_unidad_comercial`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_dc_cantidad_positiva**: `cantidad` > 0
- **ck_dc_costo_unitario**: `costo_unitario` >= 0
- **ck_dc_subtotal**: `subtotal` >= 0
- **ck_dc_subtotal_exacto**: `subtotal` = `cantidad` * `costo_unitario`

### detalle_egreso (negocio)

PK: `id_detalle_egreso`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_egreso` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_egreso` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_lote` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_unidad_comercial` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_de_lote_unidad` (`id_egreso`, `id_lote`, `id_unidad_comercial`).

- FK `detalle_egreso_id_egreso_foreign`: (`id_egreso`) → `nota_egreso` (`id_egreso`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `detalle_egreso_id_lote_foreign`: (`id_lote`) → `lote` (`id_lote`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_de_unidad_comercial`: (`id_unidad_comercial`) → `unidad_comercial` (`id_unidad_comercial`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_de_cantidad_positiva**: `cantidad` > 0

### detalle_ingreso (negocio)

PK: `id_detalle_ingreso`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_ingreso` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_ingreso` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_lote` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_unidad_comercial` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_di_lote_unidad` (`id_ingreso`, `id_lote`, `id_unidad_comercial`).

- FK `detalle_ingreso_id_ingreso_foreign`: (`id_ingreso`) → `nota_ingreso` (`id_ingreso`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `detalle_ingreso_id_lote_foreign`: (`id_lote`) → `lote` (`id_lote`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_di_unidad_comercial`: (`id_unidad_comercial`) → `unidad_comercial` (`id_unidad_comercial`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_di_cantidad_positiva**: `cantidad` > 0

### detalle_movimiento_presentacion (negocio)

PK: `id_detalle_movimiento_presentacion`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_movimiento_presentacion` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20)` | NO | sin valor |  |
| `id_movimiento_presentacion` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_existencia_presentacion` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_detalle_venta_lote` | `bigint(20) unsigned` | YES | NULL |  |

- UNIQUE `uq_dmp_venta_lote` (`id_detalle_venta_lote`).

- FK `fk_dmp_detalle_venta_lote`: (`id_detalle_venta_lote`) → `detalle_venta_lote` (`id_detalle_venta_lote`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_dmp_existencia_presentacion`: (`id_existencia_presentacion`) → `existencia_presentacion` (`id_existencia_presentacion`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_dmp_movimiento_presentacion`: (`id_movimiento_presentacion`) → `movimiento_presentacion` (`id_movimiento_presentacion`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_dmp_cantidad**: `cantidad` <> 0
- **ck_dmp_salida_venta**: `id_detalle_venta_lote` is null or `cantidad` < 0

### detalle_pago (negocio)

PK: `id_detalle_pago`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_pago` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `monto` | `decimal(18,4)` | NO | sin valor |  |
| `fecha_pago` | `datetime` | NO | sin valor |  |
| `referencia_pago` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `id_tipo_pago` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_venta` | `bigint(20) unsigned` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

- FK `detalle_pago_id_tipo_pago_foreign`: (`id_tipo_pago`) → `tipo_pago` (`id_tipo_pago`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `detalle_pago_id_venta_foreign`: (`id_venta`) → `venta` (`id_venta`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_dp_monto**: `monto` >= 0
- **ck_dp_monto_positivo**: `monto` > 0
- **ck_dp_referencia_pago**: `referencia_pago` is null or char_length(trim(`referencia_pago`)) > 0

### detalle_venta (negocio)

PK: `id_detalle_venta`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_venta` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20) unsigned` | NO | sin valor |  |
| `precio_unitario` | `decimal(18,4)` | NO | sin valor |  |
| `subtotal` | `decimal(18,4)` | NO | sin valor |  |
| `id_venta` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_unidad_comercial` | `bigint(20) unsigned` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

- FK `detalle_venta_id_unidad_comercial_foreign`: (`id_unidad_comercial`) → `unidad_comercial` (`id_unidad_comercial`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `detalle_venta_id_venta_foreign`: (`id_venta`) → `venta` (`id_venta`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_dv_cantidad_positiva**: `cantidad` > 0
- **ck_dv_precio_positivo**: `precio_unitario` > 0
- **ck_dv_precio_unitario**: `precio_unitario` >= 0
- **ck_dv_subtotal**: `subtotal` >= 0
- **ck_dv_subtotal_exacto**: `subtotal` = `cantidad` * `precio_unitario`

### detalle_venta_lote (negocio)

PK: `id_detalle_venta_lote`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_detalle_venta_lote` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_detalle_venta` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_lote` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_dvl_detalle_lote` (`id_detalle_venta`, `id_lote`).

- FK `detalle_venta_lote_id_detalle_venta_foreign`: (`id_detalle_venta`) → `detalle_venta` (`id_detalle_venta`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `detalle_venta_lote_id_lote_foreign`: (`id_lote`) → `lote` (`id_lote`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_dvl_cantidad_positiva**: `cantidad` > 0

### empleado (negocio)

PK: `id_empleado`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_empleado` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `paterno` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `materno` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `sueldo` | `decimal(18,4)` | NO | sin valor |  |
| `telefono` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `fecha_contratacion` | `date` | NO | sin valor |  |
| `ci` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `direccion` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |

- UNIQUE `uq_emp_ci` (`ci`).

FK: ninguna.

CHECK:

- **ck_emp_apellidos**: `paterno` is not null or `materno` is not null
- **ck_emp_ci**: char_length(trim(`ci`)) > 0
- **ck_emp_direccion**: `direccion` is null or char_length(trim(`direccion`)) > 0
- **ck_emp_estado**: char_length(trim(`estado`)) > 0
- **ck_emp_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_emp_materno**: `materno` is null or char_length(trim(`materno`)) > 0
- **ck_emp_nombre**: char_length(trim(`nombre`)) > 0
- **ck_emp_paterno**: `paterno` is null or char_length(trim(`paterno`)) > 0
- **ck_emp_sueldo**: `sueldo` >= 0
- **ck_emp_telefono**: `telefono` is null or char_length(trim(`telefono`)) > 0

### estante (negocio)

PK: `id_estante`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_estante` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `codigo` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `ubicacion` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |

- UNIQUE `uq_est_codigo` (`codigo`).

FK: ninguna.

CHECK:

- **ck_est_codigo**: char_length(trim(`codigo`)) > 0
- **ck_est_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0
- **ck_est_ubicacion**: char_length(trim(`ubicacion`)) > 0

### existencia_presentacion (negocio)

PK: `id_existencia_presentacion`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_existencia_presentacion` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `cantidad` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_lote` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_producto` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_unidad_comercial` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_ep_lote_unidad` (`id_lote`, `id_unidad_comercial`).

- FK `fk_ep_lote_producto`: (`id_lote`, `id_producto`) → `lote` (`id_lote`, `id_producto`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_ep_unidad_producto`: (`id_unidad_comercial`, `id_producto`) → `unidad_comercial` (`id_unidad_comercial`, `id_producto`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_ep_cantidad**: `cantidad` >= 0

### failed_jobs (auxiliar Laravel)

PK: `id`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `uuid` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `connection` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `queue` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `payload` | `longtext` | NO | sin valor | utf8mb4_unicode_ci |
| `exception` | `longtext` | NO | sin valor | utf8mb4_unicode_ci |
| `failed_at` | `timestamp` | NO | current_timestamp() |  |

- UNIQUE `failed_jobs_uuid_unique` (`uuid`).

FK: ninguna.

CHECK: ninguno.

### fila (negocio)

PK: `id_fila`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_fila` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `codigo` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `id_estante` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_fila_codigo` (`id_estante`, `codigo`).

- FK `fila_id_estante_foreign`: (`id_estante`) → `estante` (`id_estante`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_fila_codigo**: char_length(trim(`codigo`)) > 0
- **ck_fila_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0

### forma_farmaceutica (negocio)

PK: `id_forma_farmaceutica`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_forma_farmaceutica` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK:

- **ck_ff_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0
- **ck_ff_nombre**: char_length(trim(`nombre`)) > 0

### jobs (auxiliar Laravel)

PK: `id`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `queue` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `payload` | `longtext` | NO | sin valor | utf8mb4_unicode_ci |
| `attempts` | `smallint(5) unsigned` | NO | sin valor |  |
| `reserved_at` | `int(10) unsigned` | YES | NULL |  |
| `available_at` | `int(10) unsigned` | NO | sin valor |  |
| `created_at` | `int(10) unsigned` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### job_batches (auxiliar Laravel)

PK: `id`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `name` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `total_jobs` | `int(11)` | NO | sin valor |  |
| `pending_jobs` | `int(11)` | NO | sin valor |  |
| `failed_jobs` | `int(11)` | NO | sin valor |  |
| `failed_job_ids` | `longtext` | NO | sin valor | utf8mb4_unicode_ci |
| `options` | `mediumtext` | YES | NULL | utf8mb4_unicode_ci |
| `cancelled_at` | `int(11)` | YES | NULL |  |
| `created_at` | `int(11)` | NO | sin valor |  |
| `finished_at` | `int(11)` | YES | NULL |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### lote (negocio)

PK: `id_lote`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_lote` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `codigo_lote` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `fecha_fabricacion` | `date` | YES | NULL |  |
| `fecha_vencimiento` | `date` | YES | NULL |  |
| `cantidad_disponible` | `bigint(20) unsigned` | NO | sin valor |  |
| `cantidad_inicial` | `bigint(20) unsigned` | NO | sin valor |  |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `id_detalle_compra` | `bigint(20) unsigned` | YES | NULL |  |
| `id_posicion` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_producto` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_lote_producto` (`id_lote`, `id_producto`).

- FK `fk_lote_producto`: (`id_producto`) → `producto` (`id_producto`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `lote_id_detalle_compra_foreign`: (`id_detalle_compra`) → `detalle_compra` (`id_detalle_compra`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `lote_id_posicion_foreign`: (`id_posicion`) → `posicion` (`id_posicion`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_lote_cantidad_disponible**: `cantidad_disponible` >= 0
- **ck_lote_cantidad_inicial**: `cantidad_inicial` > 0
- **ck_lote_codigo_lote**: char_length(trim(`codigo_lote`)) > 0
- **ck_lote_estado**: char_length(trim(`estado`)) > 0
- **ck_lote_estado_valido**: cast(`estado` as char charset binary) in ('PENDIENTE','ACTIVO','BLOQUEADO','CANCELADO')
- **ck_lote_fechas**: `fecha_fabricacion` is null or `fecha_vencimiento` is null or `fecha_fabricacion` <= `fecha_vencimiento`
- **ck_lote_sin_stock**: `estado` not in ('PENDIENTE','CANCELADO') or `cantidad_disponible` = 0

### migrations (auxiliar Laravel)

PK: `id`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id` | `int(10) unsigned` | NO | sin valor | auto_increment |
| `migration` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `batch` | `int(11)` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### movimiento_presentacion (negocio)

PK: `id_movimiento_presentacion`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_movimiento_presentacion` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `tipo` | `varchar(30)` | NO | sin valor | utf8mb4_bin |
| `fecha` | `datetime` | NO | sin valor |  |
| `clave_operacion` | `varchar(150)` | NO | sin valor | utf8mb4_bin |
| `observacion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `id_usuario` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_compra` | `bigint(20) unsigned` | YES | NULL |  |
| `id_venta` | `bigint(20) unsigned` | YES | NULL |  |
| `id_ingreso` | `bigint(20) unsigned` | YES | NULL |  |
| `id_egreso` | `bigint(20) unsigned` | YES | NULL |  |

- UNIQUE `uq_mp_compra` (`id_compra`).
- UNIQUE `uq_mp_egreso` (`id_egreso`).
- UNIQUE `uq_mp_ingreso` (`id_ingreso`).
- UNIQUE `uq_mp_operacion` (`clave_operacion`).

- FK `fk_mp_compra`: (`id_compra`) → `compra` (`id_compra`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_mp_nota_egreso`: (`id_egreso`) → `nota_egreso` (`id_egreso`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_mp_nota_ingreso`: (`id_ingreso`) → `nota_ingreso` (`id_ingreso`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_mp_usuario`: (`id_usuario`) → `usuario` (`id_usuario`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `fk_mp_venta`: (`id_venta`) → `venta` (`id_venta`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_mp_clave_operacion**: char_length(trim(`clave_operacion`)) > 0
- **ck_mp_documento**: `tipo` = 'COMPRA' and `id_compra` is not null and `id_venta` is null and `id_ingreso` is null and `id_egreso` is null or `tipo` = 'VENTA' and `id_compra` is null and `id_venta` is not null and `id_ingreso` is null and `id_egreso` is null or `tipo` = 'INGRESO' and `id_compra` is null and `id_venta` is null and `id_ingreso` is not null and `id_egreso` is null or `tipo` = 'EGRESO' and `id_compra` is null and `id_venta` is null and `id_ingreso` is null and `id_egreso` is not null or `tipo` = 'APERTURA' and `id_compra` is null and `id_ingreso` is null and `id_egreso` is null
- **ck_mp_observacion**: `observacion` is null or char_length(trim(`observacion`)) > 0
- **ck_mp_salida_unica**: `tipo` <> 'VENTA' or `clave_operacion` = concat('VENTA:',`id_venta`,':SALIDA')
- **ck_mp_tipo**: char_length(trim(`tipo`)) > 0
- **ck_mp_tipo_valido**: cast(`tipo` as char charset binary) in ('COMPRA','VENTA','APERTURA','INGRESO','EGRESO')

### nota_egreso (negocio)

PK: `id_egreso`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_egreso` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `fecha` | `date` | NO | sin valor |  |
| `hora` | `time` | NO | sin valor |  |
| `motivo` | `text` | NO | sin valor | utf8mb4_unicode_ci |
| `observacion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `nro_doc` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `id_usuario` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_ne_documento` (`nro_doc`).

- FK `nota_egreso_id_usuario_foreign`: (`id_usuario`) → `usuario` (`id_usuario`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_ne_estado**: char_length(trim(`estado`)) > 0
- **ck_ne_estado_valido**: cast(`estado` as char charset binary) in ('BORRADOR','CONFIRMADA','CANCELADA')
- **ck_ne_motivo**: char_length(trim(`motivo`)) > 0
- **ck_ne_nro_doc**: char_length(trim(`nro_doc`)) > 0
- **ck_ne_observacion**: `observacion` is null or char_length(trim(`observacion`)) > 0

### nota_ingreso (negocio)

PK: `id_ingreso`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_ingreso` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `fecha` | `date` | NO | sin valor |  |
| `hora` | `time` | NO | sin valor |  |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `motivo` | `text` | NO | sin valor | utf8mb4_unicode_ci |
| `nro_doc` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `observacion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `id_usuario` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_ni_documento` (`nro_doc`).

- FK `nota_ingreso_id_usuario_foreign`: (`id_usuario`) → `usuario` (`id_usuario`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_ni_estado**: char_length(trim(`estado`)) > 0
- **ck_ni_estado_valido**: cast(`estado` as char charset binary) in ('BORRADOR','CONFIRMADA','CANCELADA')
- **ck_ni_motivo**: char_length(trim(`motivo`)) > 0
- **ck_ni_nro_doc**: char_length(trim(`nro_doc`)) > 0
- **ck_ni_observacion**: `observacion` is null or char_length(trim(`observacion`)) > 0

### password_reset_tokens (auxiliar Laravel)

PK: `email`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `email` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `token` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `created_at` | `timestamp` | YES | NULL |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### posicion (negocio)

PK: `id_posicion`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_posicion` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `codigo` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `id_fila` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_pos_codigo` (`id_fila`, `codigo`).

- FK `posicion_id_fila_foreign`: (`id_fila`) → `fila` (`id_fila`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_pos_codigo**: char_length(trim(`codigo`)) > 0
- **ck_pos_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0

### producto (negocio)

PK: `id_producto`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_producto` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `concentracion` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `contenido` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `stock_minimo` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_categoria` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_forma_farmaceutica` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_medida` | `bigint(20) unsigned` | NO | sin valor |  |
| `requiere_vencimiento` | `tinyint(1)` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

- FK `producto_id_categoria_foreign`: (`id_categoria`) → `categoria` (`id_categoria`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `producto_id_forma_farmaceutica_foreign`: (`id_forma_farmaceutica`) → `forma_farmaceutica` (`id_forma_farmaceutica`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `producto_id_medida_foreign`: (`id_medida`) → `umedida` (`id_medida`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_prod_concentracion**: char_length(trim(`concentracion`)) > 0
- **ck_prod_contenido**: char_length(trim(`contenido`)) > 0
- **ck_prod_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0
- **ck_prod_estado**: char_length(trim(`estado`)) > 0
- **ck_prod_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_prod_nombre**: char_length(trim(`nombre`)) > 0
- **ck_prod_requiere_vencimiento**: `requiere_vencimiento` in (0,1)
- **ck_prod_stock_minimo**: `stock_minimo` >= 0

### proveedor (negocio)

PK: `id_proveedor`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_proveedor` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `razon_social` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `nit` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `telefono` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `correo` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |
| `direccion` | `varchar(255)` | YES | NULL | utf8mb4_unicode_ci |

- UNIQUE `uq_prov_nit` (`nit`).

FK: ninguna.

CHECK:

- **ck_prov_correo**: `correo` is null or char_length(trim(`correo`)) > 0
- **ck_prov_direccion**: `direccion` is null or char_length(trim(`direccion`)) > 0
- **ck_prov_nit**: `nit` is null or char_length(trim(`nit`)) > 0
- **ck_prov_nombre**: char_length(trim(`nombre`)) > 0
- **ck_prov_razon_social**: `razon_social` is null or char_length(trim(`razon_social`)) > 0
- **ck_prov_telefono**: `telefono` is null or char_length(trim(`telefono`)) > 0

### rol (negocio)

PK: `id_rol`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_rol` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK:

- **ck_rol_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0
- **ck_rol_estado**: char_length(trim(`estado`)) > 0
- **ck_rol_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_rol_nombre**: char_length(trim(`nombre`)) > 0

### sessions (auxiliar Laravel)

PK: `id`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `user_id` | `bigint(20) unsigned` | YES | NULL |  |
| `ip_address` | `varchar(45)` | YES | NULL | utf8mb4_unicode_ci |
| `user_agent` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `payload` | `longtext` | NO | sin valor | utf8mb4_unicode_ci |
| `last_activity` | `int(11)` | NO | sin valor |  |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK: ninguno.

### tipo_pago (negocio)

PK: `id_tipo_pago`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_tipo_pago` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK:

- **ck_tp_estado**: char_length(trim(`estado`)) > 0
- **ck_tp_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_tp_nombre**: char_length(trim(`nombre`)) > 0

### umedida (negocio)

PK: `id_medida`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_medida` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `sigla` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |

UNIQUE adicionales: ninguno.

FK: ninguna.

CHECK:

- **ck_um_nombre**: char_length(trim(`nombre`)) > 0
- **ck_um_sigla**: char_length(trim(`sigla`)) > 0

### unidad_comercial (negocio)

PK: `id_unidad_comercial`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_unidad_comercial` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `nombre` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `sigla` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `descripcion` | `text` | YES | NULL | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `factor_conversion_base` | `bigint(20) unsigned` | NO | sin valor |  |
| `precio_venta` | `decimal(18,4)` | YES | NULL |  |
| `habilitada_compra` | `tinyint(1)` | NO | sin valor |  |
| `habilitada_venta` | `tinyint(1)` | NO | sin valor |  |
| `id_producto` | `bigint(20) unsigned` | NO | sin valor |  |
| `es_unidad_base` | `tinyint(1)` | NO | sin valor |  |
| `cod_barra` | `varchar(255)` | YES | NULL | utf8mb4_bin |
| `id_unidad_fraccionamiento` | `bigint(20) unsigned` | YES | NULL |  |
| `producto_base_unico` | `bigint(20) unsigned` | YES | NULL | STORED GENERATED; expresión: case when `es_unidad_base` = 1 then `id_producto` else NULL end |

- UNIQUE `uq_uc_base` (`producto_base_unico`).
- UNIQUE `uq_uc_cod_barra` (`cod_barra`).
- UNIQUE `uq_uc_producto` (`id_unidad_comercial`, `id_producto`).

- FK `fk_uc_fraccionamiento`: (`id_unidad_fraccionamiento`, `id_producto`) → `unidad_comercial` (`id_unidad_comercial`, `id_producto`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `unidad_comercial_id_producto_foreign`: (`id_producto`) → `producto` (`id_producto`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_uc_base_fraccionamiento**: `es_unidad_base` = 1 and `factor_conversion_base` = 1 and `id_unidad_fraccionamiento` is null or `es_unidad_base` = 0 and `id_unidad_fraccionamiento` is not null
- **ck_uc_cod_barra**: `cod_barra` is null or char_length(trim(`cod_barra`)) > 0
- **ck_uc_descripcion**: `descripcion` is null or char_length(trim(`descripcion`)) > 0
- **ck_uc_estado**: char_length(trim(`estado`)) > 0
- **ck_uc_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_uc_es_unidad_base**: `es_unidad_base` in (0,1)
- **ck_uc_factor**: `factor_conversion_base` >= 1
- **ck_uc_habilitada_compra**: `habilitada_compra` in (0,1)
- **ck_uc_habilitada_venta**: `habilitada_venta` in (0,1)
- **ck_uc_nombre**: char_length(trim(`nombre`)) > 0
- **ck_uc_precio_habilitado**: `habilitada_venta` = 0 or `precio_venta` is not null and `precio_venta` > 0
- **ck_uc_precio_venta**: `precio_venta` is null or `precio_venta` >= 0
- **ck_uc_sigla**: char_length(trim(`sigla`)) > 0

### users (auxiliar Laravel)

PK: `id`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `name` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `email` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `email_verified_at` | `timestamp` | YES | NULL |  |
| `password` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `remember_token` | `varchar(100)` | YES | NULL | utf8mb4_unicode_ci |
| `created_at` | `timestamp` | YES | NULL |  |
| `updated_at` | `timestamp` | YES | NULL |  |

- UNIQUE `users_email_unique` (`email`).

FK: ninguna.

CHECK: ninguno.

### usuario (negocio)

PK: `id_usuario`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_usuario` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `login` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `password` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `fecha_creacion` | `datetime` | NO | sin valor |  |
| `id_empleado` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_rol` | `bigint(20) unsigned` | NO | sin valor |  |
| `remember_token` | `varchar(100)` | YES | NULL | utf8mb4_unicode_ci |

- UNIQUE `usuario_id_empleado_unique` (`id_empleado`).
- UNIQUE `usuario_login_unique` (`login`).

- FK `usuario_id_empleado_foreign`: (`id_empleado`) → `empleado` (`id_empleado`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `usuario_id_rol_foreign`: (`id_rol`) → `rol` (`id_rol`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_usr_estado**: char_length(trim(`estado`)) > 0
- **ck_usr_estado_valido**: cast(`estado` as char charset binary) in ('ACTIVO','INACTIVO')
- **ck_usr_login**: char_length(trim(`login`)) > 0
- **ck_usr_password**: char_length(trim(`password`)) > 0

### venta (negocio)

PK: `id_venta`.

| Columna | Tipo SQL | NULL | DEFAULT | Propiedades |
|---|---|---|---|---|
| `id_venta` | `bigint(20) unsigned` | NO | sin valor | auto_increment |
| `fecha` | `date` | NO | sin valor |  |
| `monto_total` | `decimal(18,4)` | NO | sin valor |  |
| `hora` | `time` | NO | sin valor |  |
| `nro_comprobante` | `varchar(255)` | NO | sin valor | utf8mb4_unicode_ci |
| `estado` | `varchar(255)` | NO | sin valor | utf8mb4_bin |
| `id_usuario` | `bigint(20) unsigned` | NO | sin valor |  |
| `id_cliente` | `bigint(20) unsigned` | NO | sin valor |  |

- UNIQUE `uq_venta_comprobante` (`nro_comprobante`).

- FK `venta_id_cliente_foreign`: (`id_cliente`) → `cliente` (`id_cliente`), DELETE RESTRICT, UPDATE RESTRICT.
- FK `venta_id_usuario_foreign`: (`id_usuario`) → `usuario` (`id_usuario`), DELETE RESTRICT, UPDATE RESTRICT.

CHECK:

- **ck_venta_estado**: char_length(trim(`estado`)) > 0
- **ck_venta_estado_valido**: cast(`estado` as char charset binary) in ('BORRADOR','CONFIRMADA','CANCELADA')
- **ck_venta_monto_total**: `monto_total` >= 0
- **ck_venta_nro_comprobante**: char_length(trim(`nro_comprobante`)) > 0
- **ck_venta_total_positivo**: `monto_total` > 0

