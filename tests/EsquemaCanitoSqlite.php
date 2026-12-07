<?php

namespace Tests;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;

/**
 * Crea en SQLite en memoria las 28 tablas del negocio y la tabla auxiliar users de Laravel, para probar flujos
 * completos sin MariaDB y sin las migraciones (que usan sintaxis exclusiva de MariaDB y no se modifican).
 *
 * Las tablas se generaron desde docs/BASE_DE_DATOS.md, el diccionario del esquema validado: mismas columnas,
 * claves primarias, UNIQUE, claves foráneas y CHECK. Por eso incluyen columnas de la instalación real que las
 * migraciones no crean, como usuario.remember_token. Para parecerse a producción:
 * - los enteros vuelven como enteros nativos de PHP, igual que con la conexión de producción;
 * - los DECIMAL(18,4) se guardan como texto y vuelven como texto, igual que en MariaDB;
 * - los CHECK comparan esos importes en forma exacta mediante canito_decimal(), en diez milésimos;
 * - las columnas utf8mb4_unicode_ci no distinguen mayúsculas (NOCASE) y las utf8mb4_bin sí;
 * - TIMESTAMP(fecha[, hora]) se comporta como en MariaDB, porque la consulta FIFO de lotes lo usa.
 * Si el esquema real cambia, hay que actualizar el diccionario y volver a generar estas tablas.
 */
trait EsquemaCanitoSqlite
{
    protected function crearEsquemaCanito(): void
    {
        $conexion = DB::connection();
        if ($conexion->getDriverName() !== 'sqlite' || $conexion->getDatabaseName() !== ':memory:') {
            throw new LogicException('El esquema de prueba solo se crea en SQLite en memoria.');
        }
        $pdo = $conexion->getPdo();
        $pdo->sqliteCreateFunction('canito_decimal', static function (mixed $valor): ?int {
            return $valor === null ? null : BigDecimal::of((string) $valor)->toScale(4)->getUnscaledValue()->toInt();
        }, 1, PDO::SQLITE_DETERMINISTIC);
        $pdo->sqliteCreateFunction('TIMESTAMP', static function (?string $fecha, ?string $hora = '00:00:00'): ?string {
            return $fecha === null || $hora === null ? null : substr($fecha, 0, 10).' '.$hora;
        }, -1, PDO::SQLITE_DETERMINISTIC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        foreach (self::tablasCanito() as $sql) {
            $pdo->exec($sql);
        }
    }

    /** @return array<string, string> */
    private static function tablasCanito(): array
    {
        return [
            'categoria' => <<<'SQL'
            CREATE TABLE "categoria" (
                "id_categoria" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                CONSTRAINT "ck_cat_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0),
                CONSTRAINT "ck_cat_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_cat_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_cat_nombre" CHECK (length(trim(`nombre`)) > 0)
            )
            SQL,
            'cliente' => <<<'SQL'
            CREATE TABLE "cliente" (
                "id_cliente" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "apellido" TEXT COLLATE NOCASE,
                "ci" TEXT COLLATE NOCASE,
                "telefono" TEXT COLLATE NOCASE,
                "direccion" TEXT COLLATE NOCASE,
                CONSTRAINT "uq_cli_ci" UNIQUE ("ci"),
                CONSTRAINT "ck_cli_apellido" CHECK (`apellido` is null or length(trim(`apellido`)) > 0),
                CONSTRAINT "ck_cli_ci" CHECK (`ci` is null or length(trim(`ci`)) > 0),
                CONSTRAINT "ck_cli_direccion" CHECK (`direccion` is null or length(trim(`direccion`)) > 0),
                CONSTRAINT "ck_cli_nombre" CHECK (length(trim(`nombre`)) > 0),
                CONSTRAINT "ck_cli_telefono" CHECK (`telefono` is null or length(trim(`telefono`)) > 0)
            )
            SQL,
            'compra' => <<<'SQL'
            CREATE TABLE "compra" (
                "id_compra" INTEGER PRIMARY KEY AUTOINCREMENT,
                "fecha" TEXT NOT NULL,
                "estado" TEXT NOT NULL,
                "monto_total" TEXT NOT NULL,
                "nro_documento" TEXT NOT NULL COLLATE NOCASE,
                "id_usuario" INTEGER NOT NULL,
                "id_proveedor" INTEGER NOT NULL,
                CONSTRAINT "uq_compra_documento" UNIQUE ("id_proveedor", "nro_documento"),
                CONSTRAINT "compra_id_proveedor_foreign" FOREIGN KEY ("id_proveedor") REFERENCES "proveedor" ("id_proveedor") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "compra_id_usuario_foreign" FOREIGN KEY ("id_usuario") REFERENCES "usuario" ("id_usuario") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_compra_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_compra_estado_valido" CHECK (`estado` in ('BORRADOR','CONFIRMADA','CANCELADA')),
                CONSTRAINT "ck_compra_monto_total" CHECK (canito_decimal(`monto_total`) >= 0),
                CONSTRAINT "ck_compra_nro_documento" CHECK (length(trim(`nro_documento`)) > 0)
            )
            SQL,
            'detalle_compra' => <<<'SQL'
            CREATE TABLE "detalle_compra" (
                "id_detalle_compra" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "costo_unitario" TEXT NOT NULL,
                "subtotal" TEXT NOT NULL,
                "id_compra" INTEGER NOT NULL,
                "id_unidad_comercial" INTEGER NOT NULL,
                CONSTRAINT "detalle_compra_id_compra_foreign" FOREIGN KEY ("id_compra") REFERENCES "compra" ("id_compra") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "detalle_compra_id_unidad_comercial_foreign" FOREIGN KEY ("id_unidad_comercial") REFERENCES "unidad_comercial" ("id_unidad_comercial") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_dc_cantidad_positiva" CHECK (`cantidad` > 0),
                CONSTRAINT "ck_dc_costo_unitario" CHECK (canito_decimal(`costo_unitario`) >= 0),
                CONSTRAINT "ck_dc_subtotal" CHECK (canito_decimal(`subtotal`) >= 0),
                CONSTRAINT "ck_dc_subtotal_exacto" CHECK (canito_decimal(`subtotal`) = `cantidad` * canito_decimal(`costo_unitario`))
            )
            SQL,
            'detalle_egreso' => <<<'SQL'
            CREATE TABLE "detalle_egreso" (
                "id_detalle_egreso" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "id_egreso" INTEGER NOT NULL,
                "id_lote" INTEGER NOT NULL,
                "id_unidad_comercial" INTEGER NOT NULL,
                CONSTRAINT "uq_de_lote_unidad" UNIQUE ("id_egreso", "id_lote", "id_unidad_comercial"),
                CONSTRAINT "detalle_egreso_id_egreso_foreign" FOREIGN KEY ("id_egreso") REFERENCES "nota_egreso" ("id_egreso") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "detalle_egreso_id_lote_foreign" FOREIGN KEY ("id_lote") REFERENCES "lote" ("id_lote") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_de_unidad_comercial" FOREIGN KEY ("id_unidad_comercial") REFERENCES "unidad_comercial" ("id_unidad_comercial") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_de_cantidad_positiva" CHECK (`cantidad` > 0)
            )
            SQL,
            'detalle_ingreso' => <<<'SQL'
            CREATE TABLE "detalle_ingreso" (
                "id_detalle_ingreso" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "id_ingreso" INTEGER NOT NULL,
                "id_lote" INTEGER NOT NULL,
                "id_unidad_comercial" INTEGER NOT NULL,
                CONSTRAINT "uq_di_lote_unidad" UNIQUE ("id_ingreso", "id_lote", "id_unidad_comercial"),
                CONSTRAINT "detalle_ingreso_id_ingreso_foreign" FOREIGN KEY ("id_ingreso") REFERENCES "nota_ingreso" ("id_ingreso") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "detalle_ingreso_id_lote_foreign" FOREIGN KEY ("id_lote") REFERENCES "lote" ("id_lote") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_di_unidad_comercial" FOREIGN KEY ("id_unidad_comercial") REFERENCES "unidad_comercial" ("id_unidad_comercial") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_di_cantidad_positiva" CHECK (`cantidad` > 0)
            )
            SQL,
            'detalle_movimiento_presentacion' => <<<'SQL'
            CREATE TABLE "detalle_movimiento_presentacion" (
                "id_detalle_movimiento_presentacion" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "id_movimiento_presentacion" INTEGER NOT NULL,
                "id_existencia_presentacion" INTEGER NOT NULL,
                "id_detalle_venta_lote" INTEGER,
                CONSTRAINT "uq_dmp_venta_lote" UNIQUE ("id_detalle_venta_lote"),
                CONSTRAINT "fk_dmp_detalle_venta_lote" FOREIGN KEY ("id_detalle_venta_lote") REFERENCES "detalle_venta_lote" ("id_detalle_venta_lote") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_dmp_existencia_presentacion" FOREIGN KEY ("id_existencia_presentacion") REFERENCES "existencia_presentacion" ("id_existencia_presentacion") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_dmp_movimiento_presentacion" FOREIGN KEY ("id_movimiento_presentacion") REFERENCES "movimiento_presentacion" ("id_movimiento_presentacion") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_dmp_cantidad" CHECK (`cantidad` <> 0),
                CONSTRAINT "ck_dmp_salida_venta" CHECK (`id_detalle_venta_lote` is null or `cantidad` < 0)
            )
            SQL,
            'detalle_pago' => <<<'SQL'
            CREATE TABLE "detalle_pago" (
                "id_detalle_pago" INTEGER PRIMARY KEY AUTOINCREMENT,
                "monto" TEXT NOT NULL,
                "fecha_pago" TEXT NOT NULL,
                "referencia_pago" TEXT COLLATE NOCASE,
                "id_tipo_pago" INTEGER NOT NULL,
                "id_venta" INTEGER NOT NULL,
                CONSTRAINT "detalle_pago_id_tipo_pago_foreign" FOREIGN KEY ("id_tipo_pago") REFERENCES "tipo_pago" ("id_tipo_pago") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "detalle_pago_id_venta_foreign" FOREIGN KEY ("id_venta") REFERENCES "venta" ("id_venta") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_dp_monto" CHECK (canito_decimal(`monto`) >= 0),
                CONSTRAINT "ck_dp_monto_positivo" CHECK (canito_decimal(`monto`) > 0),
                CONSTRAINT "ck_dp_referencia_pago" CHECK (`referencia_pago` is null or length(trim(`referencia_pago`)) > 0)
            )
            SQL,
            'detalle_venta' => <<<'SQL'
            CREATE TABLE "detalle_venta" (
                "id_detalle_venta" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "precio_unitario" TEXT NOT NULL,
                "subtotal" TEXT NOT NULL,
                "id_venta" INTEGER NOT NULL,
                "id_unidad_comercial" INTEGER NOT NULL,
                CONSTRAINT "detalle_venta_id_unidad_comercial_foreign" FOREIGN KEY ("id_unidad_comercial") REFERENCES "unidad_comercial" ("id_unidad_comercial") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "detalle_venta_id_venta_foreign" FOREIGN KEY ("id_venta") REFERENCES "venta" ("id_venta") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_dv_cantidad_positiva" CHECK (`cantidad` > 0),
                CONSTRAINT "ck_dv_precio_positivo" CHECK (canito_decimal(`precio_unitario`) > 0),
                CONSTRAINT "ck_dv_precio_unitario" CHECK (canito_decimal(`precio_unitario`) >= 0),
                CONSTRAINT "ck_dv_subtotal" CHECK (canito_decimal(`subtotal`) >= 0),
                CONSTRAINT "ck_dv_subtotal_exacto" CHECK (canito_decimal(`subtotal`) = `cantidad` * canito_decimal(`precio_unitario`))
            )
            SQL,
            'detalle_venta_lote' => <<<'SQL'
            CREATE TABLE "detalle_venta_lote" (
                "id_detalle_venta_lote" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "id_detalle_venta" INTEGER NOT NULL,
                "id_lote" INTEGER NOT NULL,
                CONSTRAINT "uq_dvl_detalle_lote" UNIQUE ("id_detalle_venta", "id_lote"),
                CONSTRAINT "detalle_venta_lote_id_detalle_venta_foreign" FOREIGN KEY ("id_detalle_venta") REFERENCES "detalle_venta" ("id_detalle_venta") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "detalle_venta_lote_id_lote_foreign" FOREIGN KEY ("id_lote") REFERENCES "lote" ("id_lote") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_dvl_cantidad_positiva" CHECK (`cantidad` > 0)
            )
            SQL,
            'empleado' => <<<'SQL'
            CREATE TABLE "empleado" (
                "id_empleado" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "paterno" TEXT COLLATE NOCASE,
                "materno" TEXT COLLATE NOCASE,
                "sueldo" TEXT NOT NULL,
                "telefono" TEXT COLLATE NOCASE,
                "fecha_contratacion" TEXT NOT NULL,
                "ci" TEXT NOT NULL COLLATE NOCASE,
                "direccion" TEXT COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                CONSTRAINT "uq_emp_ci" UNIQUE ("ci"),
                CONSTRAINT "ck_emp_apellidos" CHECK (`paterno` is not null or `materno` is not null),
                CONSTRAINT "ck_emp_ci" CHECK (length(trim(`ci`)) > 0),
                CONSTRAINT "ck_emp_direccion" CHECK (`direccion` is null or length(trim(`direccion`)) > 0),
                CONSTRAINT "ck_emp_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_emp_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_emp_materno" CHECK (`materno` is null or length(trim(`materno`)) > 0),
                CONSTRAINT "ck_emp_nombre" CHECK (length(trim(`nombre`)) > 0),
                CONSTRAINT "ck_emp_paterno" CHECK (`paterno` is null or length(trim(`paterno`)) > 0),
                CONSTRAINT "ck_emp_sueldo" CHECK (canito_decimal(`sueldo`) >= 0),
                CONSTRAINT "ck_emp_telefono" CHECK (`telefono` is null or length(trim(`telefono`)) > 0)
            )
            SQL,
            'estante' => <<<'SQL'
            CREATE TABLE "estante" (
                "id_estante" INTEGER PRIMARY KEY AUTOINCREMENT,
                "codigo" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "ubicacion" TEXT NOT NULL COLLATE NOCASE,
                CONSTRAINT "uq_est_codigo" UNIQUE ("codigo"),
                CONSTRAINT "ck_est_codigo" CHECK (length(trim(`codigo`)) > 0),
                CONSTRAINT "ck_est_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0),
                CONSTRAINT "ck_est_ubicacion" CHECK (length(trim(`ubicacion`)) > 0)
            )
            SQL,
            'existencia_presentacion' => <<<'SQL'
            CREATE TABLE "existencia_presentacion" (
                "id_existencia_presentacion" INTEGER PRIMARY KEY AUTOINCREMENT,
                "cantidad" INTEGER NOT NULL,
                "id_lote" INTEGER NOT NULL,
                "id_producto" INTEGER NOT NULL,
                "id_unidad_comercial" INTEGER NOT NULL,
                CONSTRAINT "uq_ep_lote_unidad" UNIQUE ("id_lote", "id_unidad_comercial"),
                CONSTRAINT "fk_ep_lote_producto" FOREIGN KEY ("id_lote", "id_producto") REFERENCES "lote" ("id_lote", "id_producto") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_ep_unidad_producto" FOREIGN KEY ("id_unidad_comercial", "id_producto") REFERENCES "unidad_comercial" ("id_unidad_comercial", "id_producto") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_ep_cantidad" CHECK (`cantidad` >= 0)
            )
            SQL,
            'fila' => <<<'SQL'
            CREATE TABLE "fila" (
                "id_fila" INTEGER PRIMARY KEY AUTOINCREMENT,
                "codigo" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "id_estante" INTEGER NOT NULL,
                CONSTRAINT "uq_fila_codigo" UNIQUE ("id_estante", "codigo"),
                CONSTRAINT "fila_id_estante_foreign" FOREIGN KEY ("id_estante") REFERENCES "estante" ("id_estante") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_fila_codigo" CHECK (length(trim(`codigo`)) > 0),
                CONSTRAINT "ck_fila_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0)
            )
            SQL,
            'forma_farmaceutica' => <<<'SQL'
            CREATE TABLE "forma_farmaceutica" (
                "id_forma_farmaceutica" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                CONSTRAINT "ck_ff_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0),
                CONSTRAINT "ck_ff_nombre" CHECK (length(trim(`nombre`)) > 0)
            )
            SQL,
            'lote' => <<<'SQL'
            CREATE TABLE "lote" (
                "id_lote" INTEGER PRIMARY KEY AUTOINCREMENT,
                "codigo_lote" TEXT NOT NULL COLLATE NOCASE,
                "fecha_fabricacion" TEXT,
                "fecha_vencimiento" TEXT,
                "cantidad_disponible" INTEGER NOT NULL,
                "cantidad_inicial" INTEGER NOT NULL,
                "estado" TEXT NOT NULL,
                "id_detalle_compra" INTEGER,
                "id_posicion" INTEGER NOT NULL,
                "id_producto" INTEGER NOT NULL,
                CONSTRAINT "uq_lote_producto" UNIQUE ("id_lote", "id_producto"),
                CONSTRAINT "fk_lote_producto" FOREIGN KEY ("id_producto") REFERENCES "producto" ("id_producto") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "lote_id_detalle_compra_foreign" FOREIGN KEY ("id_detalle_compra") REFERENCES "detalle_compra" ("id_detalle_compra") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "lote_id_posicion_foreign" FOREIGN KEY ("id_posicion") REFERENCES "posicion" ("id_posicion") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_lote_cantidad_disponible" CHECK (`cantidad_disponible` >= 0),
                CONSTRAINT "ck_lote_cantidad_inicial" CHECK (`cantidad_inicial` > 0),
                CONSTRAINT "ck_lote_codigo_lote" CHECK (length(trim(`codigo_lote`)) > 0),
                CONSTRAINT "ck_lote_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_lote_estado_valido" CHECK (`estado` in ('PENDIENTE','ACTIVO','BLOQUEADO','CANCELADO')),
                CONSTRAINT "ck_lote_fechas" CHECK (`fecha_fabricacion` is null or `fecha_vencimiento` is null or `fecha_fabricacion` <= `fecha_vencimiento`),
                CONSTRAINT "ck_lote_sin_stock" CHECK (`estado` not in ('PENDIENTE','CANCELADO') or `cantidad_disponible` = 0)
            )
            SQL,
            'movimiento_presentacion' => <<<'SQL'
            CREATE TABLE "movimiento_presentacion" (
                "id_movimiento_presentacion" INTEGER PRIMARY KEY AUTOINCREMENT,
                "tipo" TEXT NOT NULL,
                "fecha" TEXT NOT NULL,
                "clave_operacion" TEXT NOT NULL,
                "observacion" TEXT COLLATE NOCASE,
                "id_usuario" INTEGER NOT NULL,
                "id_compra" INTEGER,
                "id_venta" INTEGER,
                "id_ingreso" INTEGER,
                "id_egreso" INTEGER,
                CONSTRAINT "uq_mp_compra" UNIQUE ("id_compra"),
                CONSTRAINT "uq_mp_egreso" UNIQUE ("id_egreso"),
                CONSTRAINT "uq_mp_ingreso" UNIQUE ("id_ingreso"),
                CONSTRAINT "uq_mp_operacion" UNIQUE ("clave_operacion"),
                CONSTRAINT "fk_mp_compra" FOREIGN KEY ("id_compra") REFERENCES "compra" ("id_compra") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_mp_nota_egreso" FOREIGN KEY ("id_egreso") REFERENCES "nota_egreso" ("id_egreso") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_mp_nota_ingreso" FOREIGN KEY ("id_ingreso") REFERENCES "nota_ingreso" ("id_ingreso") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_mp_usuario" FOREIGN KEY ("id_usuario") REFERENCES "usuario" ("id_usuario") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "fk_mp_venta" FOREIGN KEY ("id_venta") REFERENCES "venta" ("id_venta") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_mp_clave_operacion" CHECK (length(trim(`clave_operacion`)) > 0),
                CONSTRAINT "ck_mp_documento" CHECK (`tipo` = 'COMPRA' and `id_compra` is not null and `id_venta` is null and `id_ingreso` is null and `id_egreso` is null or `tipo` = 'VENTA' and `id_compra` is null and `id_venta` is not null and `id_ingreso` is null and `id_egreso` is null or `tipo` = 'INGRESO' and `id_compra` is null and `id_venta` is null and `id_ingreso` is not null and `id_egreso` is null or `tipo` = 'EGRESO' and `id_compra` is null and `id_venta` is null and `id_ingreso` is null and `id_egreso` is not null or `tipo` = 'APERTURA' and `id_compra` is null and `id_ingreso` is null and `id_egreso` is null),
                CONSTRAINT "ck_mp_observacion" CHECK (`observacion` is null or length(trim(`observacion`)) > 0),
                CONSTRAINT "ck_mp_salida_unica" CHECK (`tipo` <> 'VENTA' or `clave_operacion` = ('VENTA:' || `id_venta` || ':SALIDA')),
                CONSTRAINT "ck_mp_tipo" CHECK (length(trim(`tipo`)) > 0),
                CONSTRAINT "ck_mp_tipo_valido" CHECK (`tipo` in ('COMPRA','VENTA','APERTURA','INGRESO','EGRESO'))
            )
            SQL,
            'nota_egreso' => <<<'SQL'
            CREATE TABLE "nota_egreso" (
                "id_egreso" INTEGER PRIMARY KEY AUTOINCREMENT,
                "fecha" TEXT NOT NULL,
                "hora" TEXT NOT NULL,
                "motivo" TEXT NOT NULL COLLATE NOCASE,
                "observacion" TEXT COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                "nro_doc" TEXT NOT NULL COLLATE NOCASE,
                "id_usuario" INTEGER NOT NULL,
                CONSTRAINT "uq_ne_documento" UNIQUE ("nro_doc"),
                CONSTRAINT "nota_egreso_id_usuario_foreign" FOREIGN KEY ("id_usuario") REFERENCES "usuario" ("id_usuario") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_ne_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_ne_estado_valido" CHECK (`estado` in ('BORRADOR','CONFIRMADA','CANCELADA')),
                CONSTRAINT "ck_ne_motivo" CHECK (length(trim(`motivo`)) > 0),
                CONSTRAINT "ck_ne_nro_doc" CHECK (length(trim(`nro_doc`)) > 0),
                CONSTRAINT "ck_ne_observacion" CHECK (`observacion` is null or length(trim(`observacion`)) > 0)
            )
            SQL,
            'nota_ingreso' => <<<'SQL'
            CREATE TABLE "nota_ingreso" (
                "id_ingreso" INTEGER PRIMARY KEY AUTOINCREMENT,
                "fecha" TEXT NOT NULL,
                "hora" TEXT NOT NULL,
                "estado" TEXT NOT NULL,
                "motivo" TEXT NOT NULL COLLATE NOCASE,
                "nro_doc" TEXT NOT NULL COLLATE NOCASE,
                "observacion" TEXT COLLATE NOCASE,
                "id_usuario" INTEGER NOT NULL,
                CONSTRAINT "uq_ni_documento" UNIQUE ("nro_doc"),
                CONSTRAINT "nota_ingreso_id_usuario_foreign" FOREIGN KEY ("id_usuario") REFERENCES "usuario" ("id_usuario") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_ni_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_ni_estado_valido" CHECK (`estado` in ('BORRADOR','CONFIRMADA','CANCELADA')),
                CONSTRAINT "ck_ni_motivo" CHECK (length(trim(`motivo`)) > 0),
                CONSTRAINT "ck_ni_nro_doc" CHECK (length(trim(`nro_doc`)) > 0),
                CONSTRAINT "ck_ni_observacion" CHECK (`observacion` is null or length(trim(`observacion`)) > 0)
            )
            SQL,
            'posicion' => <<<'SQL'
            CREATE TABLE "posicion" (
                "id_posicion" INTEGER PRIMARY KEY AUTOINCREMENT,
                "codigo" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "id_fila" INTEGER NOT NULL,
                CONSTRAINT "uq_pos_codigo" UNIQUE ("id_fila", "codigo"),
                CONSTRAINT "posicion_id_fila_foreign" FOREIGN KEY ("id_fila") REFERENCES "fila" ("id_fila") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_pos_codigo" CHECK (length(trim(`codigo`)) > 0),
                CONSTRAINT "ck_pos_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0)
            )
            SQL,
            'producto' => <<<'SQL'
            CREATE TABLE "producto" (
                "id_producto" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "concentracion" TEXT NOT NULL COLLATE NOCASE,
                "contenido" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                "stock_minimo" INTEGER NOT NULL,
                "id_categoria" INTEGER NOT NULL,
                "id_forma_farmaceutica" INTEGER NOT NULL,
                "id_medida" INTEGER NOT NULL,
                "requiere_vencimiento" INTEGER NOT NULL,
                CONSTRAINT "producto_id_categoria_foreign" FOREIGN KEY ("id_categoria") REFERENCES "categoria" ("id_categoria") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "producto_id_forma_farmaceutica_foreign" FOREIGN KEY ("id_forma_farmaceutica") REFERENCES "forma_farmaceutica" ("id_forma_farmaceutica") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "producto_id_medida_foreign" FOREIGN KEY ("id_medida") REFERENCES "umedida" ("id_medida") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_prod_concentracion" CHECK (length(trim(`concentracion`)) > 0),
                CONSTRAINT "ck_prod_contenido" CHECK (length(trim(`contenido`)) > 0),
                CONSTRAINT "ck_prod_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0),
                CONSTRAINT "ck_prod_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_prod_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_prod_nombre" CHECK (length(trim(`nombre`)) > 0),
                CONSTRAINT "ck_prod_requiere_vencimiento" CHECK (`requiere_vencimiento` in (0,1)),
                CONSTRAINT "ck_prod_stock_minimo" CHECK (`stock_minimo` >= 0)
            )
            SQL,
            'proveedor' => <<<'SQL'
            CREATE TABLE "proveedor" (
                "id_proveedor" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "razon_social" TEXT COLLATE NOCASE,
                "nit" TEXT COLLATE NOCASE,
                "telefono" TEXT COLLATE NOCASE,
                "correo" TEXT COLLATE NOCASE,
                "direccion" TEXT COLLATE NOCASE,
                CONSTRAINT "uq_prov_nit" UNIQUE ("nit"),
                CONSTRAINT "ck_prov_correo" CHECK (`correo` is null or length(trim(`correo`)) > 0),
                CONSTRAINT "ck_prov_direccion" CHECK (`direccion` is null or length(trim(`direccion`)) > 0),
                CONSTRAINT "ck_prov_nit" CHECK (`nit` is null or length(trim(`nit`)) > 0),
                CONSTRAINT "ck_prov_nombre" CHECK (length(trim(`nombre`)) > 0),
                CONSTRAINT "ck_prov_razon_social" CHECK (`razon_social` is null or length(trim(`razon_social`)) > 0),
                CONSTRAINT "ck_prov_telefono" CHECK (`telefono` is null or length(trim(`telefono`)) > 0)
            )
            SQL,
            'rol' => <<<'SQL'
            CREATE TABLE "rol" (
                "id_rol" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                CONSTRAINT "ck_rol_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0),
                CONSTRAINT "ck_rol_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_rol_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_rol_nombre" CHECK (length(trim(`nombre`)) > 0)
            )
            SQL,
            'tipo_pago' => <<<'SQL'
            CREATE TABLE "tipo_pago" (
                "id_tipo_pago" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                CONSTRAINT "ck_tp_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_tp_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_tp_nombre" CHECK (length(trim(`nombre`)) > 0)
            )
            SQL,
            'umedida' => <<<'SQL'
            CREATE TABLE "umedida" (
                "id_medida" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "sigla" TEXT NOT NULL COLLATE NOCASE,
                CONSTRAINT "ck_um_nombre" CHECK (length(trim(`nombre`)) > 0),
                CONSTRAINT "ck_um_sigla" CHECK (length(trim(`sigla`)) > 0)
            )
            SQL,
            'unidad_comercial' => <<<'SQL'
            CREATE TABLE "unidad_comercial" (
                "id_unidad_comercial" INTEGER PRIMARY KEY AUTOINCREMENT,
                "nombre" TEXT NOT NULL COLLATE NOCASE,
                "sigla" TEXT NOT NULL COLLATE NOCASE,
                "descripcion" TEXT COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                "factor_conversion_base" INTEGER NOT NULL,
                "precio_venta" TEXT,
                "habilitada_compra" INTEGER NOT NULL,
                "habilitada_venta" INTEGER NOT NULL,
                "id_producto" INTEGER NOT NULL,
                "es_unidad_base" INTEGER NOT NULL,
                "cod_barra" TEXT,
                "id_unidad_fraccionamiento" INTEGER,
                "producto_base_unico" INTEGER GENERATED ALWAYS AS (case when `es_unidad_base` = 1 then `id_producto` else NULL end) STORED,
                CONSTRAINT "uq_uc_base" UNIQUE ("producto_base_unico"),
                CONSTRAINT "uq_uc_cod_barra" UNIQUE ("cod_barra"),
                CONSTRAINT "uq_uc_producto" UNIQUE ("id_unidad_comercial", "id_producto"),
                CONSTRAINT "fk_uc_fraccionamiento" FOREIGN KEY ("id_unidad_fraccionamiento", "id_producto") REFERENCES "unidad_comercial" ("id_unidad_comercial", "id_producto") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "unidad_comercial_id_producto_foreign" FOREIGN KEY ("id_producto") REFERENCES "producto" ("id_producto") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_uc_base_fraccionamiento" CHECK (`es_unidad_base` = 1 and `factor_conversion_base` = 1 and `id_unidad_fraccionamiento` is null or `es_unidad_base` = 0 and `id_unidad_fraccionamiento` is not null),
                CONSTRAINT "ck_uc_cod_barra" CHECK (`cod_barra` is null or length(trim(`cod_barra`)) > 0),
                CONSTRAINT "ck_uc_descripcion" CHECK (`descripcion` is null or length(trim(`descripcion`)) > 0),
                CONSTRAINT "ck_uc_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_uc_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_uc_es_unidad_base" CHECK (`es_unidad_base` in (0,1)),
                CONSTRAINT "ck_uc_factor" CHECK (`factor_conversion_base` >= 1),
                CONSTRAINT "ck_uc_habilitada_compra" CHECK (`habilitada_compra` in (0,1)),
                CONSTRAINT "ck_uc_habilitada_venta" CHECK (`habilitada_venta` in (0,1)),
                CONSTRAINT "ck_uc_nombre" CHECK (length(trim(`nombre`)) > 0),
                CONSTRAINT "ck_uc_precio_habilitado" CHECK (`habilitada_venta` = 0 or canito_decimal(`precio_venta`) is not null and canito_decimal(`precio_venta`) > 0),
                CONSTRAINT "ck_uc_precio_venta" CHECK (canito_decimal(`precio_venta`) is null or canito_decimal(`precio_venta`) >= 0),
                CONSTRAINT "ck_uc_sigla" CHECK (length(trim(`sigla`)) > 0)
            )
            SQL,
            'users' => <<<'SQL'
            CREATE TABLE "users" (
                "id" INTEGER PRIMARY KEY AUTOINCREMENT,
                "name" TEXT NOT NULL COLLATE NOCASE,
                "email" TEXT NOT NULL COLLATE NOCASE,
                "email_verified_at" TEXT,
                "password" TEXT NOT NULL COLLATE NOCASE,
                "remember_token" TEXT COLLATE NOCASE,
                "created_at" TEXT,
                "updated_at" TEXT,
                CONSTRAINT "users_email_unique" UNIQUE ("email")
            )
            SQL,
            'usuario' => <<<'SQL'
            CREATE TABLE "usuario" (
                "id_usuario" INTEGER PRIMARY KEY AUTOINCREMENT,
                "login" TEXT NOT NULL COLLATE NOCASE,
                "password" TEXT NOT NULL COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                "fecha_creacion" TEXT NOT NULL,
                "id_empleado" INTEGER NOT NULL,
                "id_rol" INTEGER NOT NULL,
                "remember_token" TEXT COLLATE NOCASE,
                CONSTRAINT "usuario_id_empleado_unique" UNIQUE ("id_empleado"),
                CONSTRAINT "usuario_login_unique" UNIQUE ("login"),
                CONSTRAINT "usuario_id_empleado_foreign" FOREIGN KEY ("id_empleado") REFERENCES "empleado" ("id_empleado") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "usuario_id_rol_foreign" FOREIGN KEY ("id_rol") REFERENCES "rol" ("id_rol") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_usr_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_usr_estado_valido" CHECK (`estado` in ('ACTIVO','INACTIVO')),
                CONSTRAINT "ck_usr_login" CHECK (length(trim(`login`)) > 0),
                CONSTRAINT "ck_usr_password" CHECK (length(trim(`password`)) > 0)
            )
            SQL,
            'venta' => <<<'SQL'
            CREATE TABLE "venta" (
                "id_venta" INTEGER PRIMARY KEY AUTOINCREMENT,
                "fecha" TEXT NOT NULL,
                "monto_total" TEXT NOT NULL,
                "hora" TEXT NOT NULL,
                "nro_comprobante" TEXT NOT NULL COLLATE NOCASE,
                "estado" TEXT NOT NULL,
                "id_usuario" INTEGER NOT NULL,
                "id_cliente" INTEGER NOT NULL,
                CONSTRAINT "uq_venta_comprobante" UNIQUE ("nro_comprobante"),
                CONSTRAINT "venta_id_cliente_foreign" FOREIGN KEY ("id_cliente") REFERENCES "cliente" ("id_cliente") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "venta_id_usuario_foreign" FOREIGN KEY ("id_usuario") REFERENCES "usuario" ("id_usuario") ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT "ck_venta_estado" CHECK (length(trim(`estado`)) > 0),
                CONSTRAINT "ck_venta_estado_valido" CHECK (`estado` in ('BORRADOR','CONFIRMADA','CANCELADA')),
                CONSTRAINT "ck_venta_monto_total" CHECK (canito_decimal(`monto_total`) >= 0),
                CONSTRAINT "ck_venta_nro_comprobante" CHECK (length(trim(`nro_comprobante`)) > 0),
                CONSTRAINT "ck_venta_total_positivo" CHECK (canito_decimal(`monto_total`) > 0)
            )
            SQL,
        ];
    }
}
