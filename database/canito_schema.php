<?php

/** Approved physical definition; this file executes no SQL. */
return [
    'baseline_migrations' => [
        '0001_01_01_000000_create_users_table',
        '0001_01_01_000001_create_cache_table',
        '0001_01_01_000002_create_jobs_table',
        '2026_11_08_203829_create_01_empleado_table',
        '2026_11_08_203830_create_02_rol_table',
        '2026_11_08_203831_create_03_usuario_table',
        '2026_11_08_203832_create_04_tipo_pago_table',
        '2026_11_08_203833_create_05_cliente_table',
        '2026_11_08_203834_create_06_proveedor_table',
        '2026_11_08_203835_create_07_categoria_table',
        '2026_11_08_203836_create_08_forma_farmaceutica_table',
        '2026_11_08_203837_create_09_umedida_table',
        '2026_11_08_203838_create_10_estante_table',
        '2026_11_08_203839_create_11_fila_table',
        '2026_11_08_203840_create_12_posicion_table',
        '2026_11_08_203841_create_13_producto_table',
        '2026_11_08_203842_create_14_unidad_comercial_table',
        '2026_11_08_203843_create_15_compra_table',
        '2026_11_08_203844_create_16_detalle_compra_table',
        '2026_11_08_203845_create_17_lote_table',
        '2026_11_08_203846_create_18_venta_table',
        '2026_11_08_203847_create_19_detalle_pago_table',
        '2026_11_08_203848_create_20_detalle_venta_table',
        '2026_11_08_203849_create_21_detalle_venta_lote_table',
        '2026_11_08_203850_create_22_nota_ingreso_table',
        '2026_11_08_203851_create_23_detalle_ingreso_table',
        '2026_11_08_203852_create_24_nota_egreso_table',
        '2026_11_08_203853_create_25_detalle_egreso_table',
        '2026_11_09_023043_add_login_authentication_to_usuario_table',
    ],
    'stages' => [
        '2026_11_09_043420_adecuar_nombres_detalles_venta',
        '2026_11_09_043421_adecuar_nulabilidad_catalogos',
        '2026_11_09_043422_adecuar_nulabilidad_operaciones',
        '2026_11_09_043423_incorporar_columnas_presentaciones_y_lotes',
        '2026_11_09_043424_normalizar_estados_catalogos',
        '2026_11_09_043425_incorporar_indices_unicos_canito',
        '2026_11_09_043426_incorporar_claves_foraneas_canito',
        '2026_11_09_043427_incorporar_checks_canito',
        '2026_11_09_043428_retirar_cod_barra_producto_preservado',
        '2026_11_09_043436_create_26_existencia_presentacion_table',
        '2026_11_09_043439_create_27_movimiento_presentacion_table',
        '2026_11_09_043440_create_28_detalle_movimiento_presentacion_table',
    ],
    'retained_columns' => [
        'producto' => [
            'cod_barra' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null, 'collation' => 'utf8mb4_unicode_ci', 'optional' => true],
        ],
        'usuario' => [
            'remember_token' => ['type' => 'v100', 'nullable' => true, 'auto' => false, 'default' => null],
        ],
    ],
    'tables' => [
        'empleado' => [
            'primary' => 'id_empleado',
            'columns' => [
                'id_empleado' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'paterno' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'materno' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'sueldo' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'telefono' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'fecha_contratacion' => ['type' => 'd', 'nullable' => false, 'auto' => false, 'default' => null],
                'ci' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'direccion' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_emp_ci' => ['ci'],
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_emp_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_emp_paterno' => '`paterno` IS NULL OR CHAR_LENGTH(TRIM(`paterno`)) > 0',
                'ck_emp_materno' => '`materno` IS NULL OR CHAR_LENGTH(TRIM(`materno`)) > 0',
                'ck_emp_sueldo' => '`sueldo` >= 0',
                'ck_emp_telefono' => '`telefono` IS NULL OR CHAR_LENGTH(TRIM(`telefono`)) > 0',
                'ck_emp_ci' => 'CHAR_LENGTH(TRIM(`ci`)) > 0',
                'ck_emp_direccion' => '`direccion` IS NULL OR CHAR_LENGTH(TRIM(`direccion`)) > 0',
                'ck_emp_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_emp_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
                'ck_emp_apellidos' => '`paterno` IS NOT NULL OR `materno` IS NOT NULL',
            ],
        ],
        'rol' => [
            'primary' => 'id_rol',
            'columns' => [
                'id_rol' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_rol_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_rol_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
                'ck_rol_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_rol_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
            ],
        ],
        'usuario' => [
            'primary' => 'id_usuario',
            'columns' => [
                'id_usuario' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'login' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'password' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'fecha_creacion' => ['type' => 'dt', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_empleado' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_rol' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_usr_login' => ['login'],
                'uq_usr_empleado' => ['id_empleado'],
            ],
            'foreign_keys' => [
                'fk_usr_empleado' => ['columns' => ['id_empleado'], 'table' => 'empleado', 'references' => ['id_empleado']],
                'fk_usr_rol' => ['columns' => ['id_rol'], 'table' => 'rol', 'references' => ['id_rol']],
            ],
            'checks' => [
                'ck_usr_login' => 'CHAR_LENGTH(TRIM(`login`)) > 0',
                'ck_usr_password' => 'CHAR_LENGTH(TRIM(`password`)) > 0',
                'ck_usr_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_usr_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
            ],
        ],
        'tipo_pago' => [
            'primary' => 'id_tipo_pago',
            'columns' => [
                'id_tipo_pago' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_tp_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_tp_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_tp_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
            ],
        ],
        'cliente' => [
            'primary' => 'id_cliente',
            'columns' => [
                'id_cliente' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'apellido' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'ci' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'telefono' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'direccion' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_cli_ci' => ['ci'],
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_cli_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_cli_apellido' => '`apellido` IS NULL OR CHAR_LENGTH(TRIM(`apellido`)) > 0',
                'ck_cli_ci' => '`ci` IS NULL OR CHAR_LENGTH(TRIM(`ci`)) > 0',
                'ck_cli_telefono' => '`telefono` IS NULL OR CHAR_LENGTH(TRIM(`telefono`)) > 0',
                'ck_cli_direccion' => '`direccion` IS NULL OR CHAR_LENGTH(TRIM(`direccion`)) > 0',
            ],
        ],
        'proveedor' => [
            'primary' => 'id_proveedor',
            'columns' => [
                'id_proveedor' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'razon_social' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'nit' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'telefono' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'correo' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'direccion' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_prov_nit' => ['nit'],
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_prov_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_prov_razon_social' => '`razon_social` IS NULL OR CHAR_LENGTH(TRIM(`razon_social`)) > 0',
                'ck_prov_nit' => '`nit` IS NULL OR CHAR_LENGTH(TRIM(`nit`)) > 0',
                'ck_prov_telefono' => '`telefono` IS NULL OR CHAR_LENGTH(TRIM(`telefono`)) > 0',
                'ck_prov_correo' => '`correo` IS NULL OR CHAR_LENGTH(TRIM(`correo`)) > 0',
                'ck_prov_direccion' => '`direccion` IS NULL OR CHAR_LENGTH(TRIM(`direccion`)) > 0',
            ],
        ],
        'categoria' => [
            'primary' => 'id_categoria',
            'columns' => [
                'id_categoria' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_cat_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_cat_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
                'ck_cat_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_cat_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
            ],
        ],
        'forma_farmaceutica' => [
            'primary' => 'id_forma_farmaceutica',
            'columns' => [
                'id_forma_farmaceutica' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_ff_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_ff_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            ],
        ],
        'umedida' => [
            'primary' => 'id_medida',
            'columns' => [
                'id_medida' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'sigla' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_um_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_um_sigla' => 'CHAR_LENGTH(TRIM(`sigla`)) > 0',
            ],
        ],
        'estante' => [
            'primary' => 'id_estante',
            'columns' => [
                'id_estante' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'codigo' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'ubicacion' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_est_codigo' => ['codigo'],
            ],
            'foreign_keys' => [
            ],
            'checks' => [
                'ck_est_codigo' => 'CHAR_LENGTH(TRIM(`codigo`)) > 0',
                'ck_est_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
                'ck_est_ubicacion' => 'CHAR_LENGTH(TRIM(`ubicacion`)) > 0',
            ],
        ],
        'fila' => [
            'primary' => 'id_fila',
            'columns' => [
                'id_fila' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'codigo' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_estante' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_fila_codigo' => ['id_estante', 'codigo'],
            ],
            'foreign_keys' => [
                'fk_fila_estante' => ['columns' => ['id_estante'], 'table' => 'estante', 'references' => ['id_estante']],
            ],
            'checks' => [
                'ck_fila_codigo' => 'CHAR_LENGTH(TRIM(`codigo`)) > 0',
                'ck_fila_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            ],
        ],
        'posicion' => [
            'primary' => 'id_posicion',
            'columns' => [
                'id_posicion' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'codigo' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_fila' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_pos_codigo' => ['id_fila', 'codigo'],
            ],
            'foreign_keys' => [
                'fk_pos_fila' => ['columns' => ['id_fila'], 'table' => 'fila', 'references' => ['id_fila']],
            ],
            'checks' => [
                'ck_pos_codigo' => 'CHAR_LENGTH(TRIM(`codigo`)) > 0',
                'ck_pos_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
            ],
        ],
        'producto' => [
            'primary' => 'id_producto',
            'columns' => [
                'id_producto' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'concentracion' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'contenido' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'stock_minimo' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'requiere_vencimiento' => ['type' => 'b', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_categoria' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_forma_farmaceutica' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_medida' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
                'fk_prod_categoria' => ['columns' => ['id_categoria'], 'table' => 'categoria', 'references' => ['id_categoria']],
                'fk_prod_forma_farmaceutica' => ['columns' => ['id_forma_farmaceutica'], 'table' => 'forma_farmaceutica', 'references' => ['id_forma_farmaceutica']],
                'fk_prod_umedida' => ['columns' => ['id_medida'], 'table' => 'umedida', 'references' => ['id_medida']],
            ],
            'checks' => [
                'ck_prod_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_prod_concentracion' => 'CHAR_LENGTH(TRIM(`concentracion`)) > 0',
                'ck_prod_contenido' => 'CHAR_LENGTH(TRIM(`contenido`)) > 0',
                'ck_prod_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
                'ck_prod_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_prod_requiere_vencimiento' => '`requiere_vencimiento` IN (0, 1)',
                'ck_prod_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
                'ck_prod_stock_minimo' => '`stock_minimo` >= 0',
            ],
        ],
        'unidad_comercial' => [
            'primary' => 'id_unidad_comercial',
            'columns' => [
                'id_unidad_comercial' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'nombre' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'sigla' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'descripcion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'factor_conversion_base' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'es_unidad_base' => ['type' => 'b', 'nullable' => false, 'auto' => false, 'default' => null],
                'precio_venta' => ['type' => 'm', 'nullable' => true, 'auto' => false, 'default' => null],
                'habilitada_compra' => ['type' => 'b', 'nullable' => false, 'auto' => false, 'default' => null],
                'habilitada_venta' => ['type' => 'b', 'nullable' => false, 'auto' => false, 'default' => null],
                'cod_barra' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'producto_base_unico' => ['type' => 'g', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_producto' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_unidad_fraccionamiento' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_uc_cod_barra' => ['cod_barra'],
                'uq_uc_base' => ['producto_base_unico'],
                'uq_uc_producto' => ['id_unidad_comercial', 'id_producto'],
            ],
            'foreign_keys' => [
                'fk_uc_producto' => ['columns' => ['id_producto'], 'table' => 'producto', 'references' => ['id_producto']],
                'fk_uc_fraccionamiento' => ['columns' => ['id_unidad_fraccionamiento', 'id_producto'], 'table' => 'unidad_comercial', 'references' => ['id_unidad_comercial', 'id_producto']],
            ],
            'checks' => [
                'ck_uc_nombre' => 'CHAR_LENGTH(TRIM(`nombre`)) > 0',
                'ck_uc_sigla' => 'CHAR_LENGTH(TRIM(`sigla`)) > 0',
                'ck_uc_descripcion' => '`descripcion` IS NULL OR CHAR_LENGTH(TRIM(`descripcion`)) > 0',
                'ck_uc_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_uc_es_unidad_base' => '`es_unidad_base` IN (0, 1)',
                'ck_uc_precio_venta' => '`precio_venta` IS NULL OR `precio_venta` >= 0',
                'ck_uc_habilitada_compra' => '`habilitada_compra` IN (0, 1)',
                'ck_uc_habilitada_venta' => '`habilitada_venta` IN (0, 1)',
                'ck_uc_cod_barra' => '`cod_barra` IS NULL OR CHAR_LENGTH(TRIM(`cod_barra`)) > 0',
                'ck_uc_estado_valido' => 'BINARY `estado` IN (\'ACTIVO\', \'INACTIVO\')',
                'ck_uc_factor' => '`factor_conversion_base` >= 1',
                'ck_uc_base_fraccionamiento' => '(`es_unidad_base` = 1 AND `factor_conversion_base` = 1 AND `id_unidad_fraccionamiento` IS NULL) OR (`es_unidad_base` = 0 AND `id_unidad_fraccionamiento` IS NOT NULL)',
                'ck_uc_precio_habilitado' => '`habilitada_venta` = 0 OR (`precio_venta` IS NOT NULL AND `precio_venta` > 0)',
            ],
        ],
        'compra' => [
            'primary' => 'id_compra',
            'columns' => [
                'id_compra' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'fecha' => ['type' => 'd', 'nullable' => false, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'monto_total' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'nro_documento' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_usuario' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_proveedor' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_compra_documento' => ['id_proveedor', 'nro_documento'],
            ],
            'foreign_keys' => [
                'fk_compra_usuario' => ['columns' => ['id_usuario'], 'table' => 'usuario', 'references' => ['id_usuario']],
                'fk_compra_proveedor' => ['columns' => ['id_proveedor'], 'table' => 'proveedor', 'references' => ['id_proveedor']],
            ],
            'checks' => [
                'ck_compra_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_compra_monto_total' => '`monto_total` >= 0',
                'ck_compra_nro_documento' => 'CHAR_LENGTH(TRIM(`nro_documento`)) > 0',
                'ck_compra_estado_valido' => 'BINARY `estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
            ],
        ],
        'detalle_compra' => [
            'primary' => 'id_detalle_compra',
            'columns' => [
                'id_detalle_compra' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'costo_unitario' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'subtotal' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_compra' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_unidad_comercial' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
                'fk_dc_compra' => ['columns' => ['id_compra'], 'table' => 'compra', 'references' => ['id_compra']],
                'fk_dc_unidad_comercial' => ['columns' => ['id_unidad_comercial'], 'table' => 'unidad_comercial', 'references' => ['id_unidad_comercial']],
            ],
            'checks' => [
                'ck_dc_costo_unitario' => '`costo_unitario` >= 0',
                'ck_dc_subtotal' => '`subtotal` >= 0',
                'ck_dc_cantidad_positiva' => '`cantidad` > 0',
                'ck_dc_subtotal_exacto' => '`subtotal` = `cantidad` * `costo_unitario`',
            ],
        ],
        'lote' => [
            'primary' => 'id_lote',
            'columns' => [
                'id_lote' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'codigo_lote' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'fecha_fabricacion' => ['type' => 'd', 'nullable' => true, 'auto' => false, 'default' => null],
                'fecha_vencimiento' => ['type' => 'd', 'nullable' => true, 'auto' => false, 'default' => null],
                'cantidad_disponible' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'cantidad_inicial' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_detalle_compra' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_posicion' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_producto' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_lote_producto' => ['id_lote', 'id_producto'],
            ],
            'foreign_keys' => [
                'fk_lote_detalle_compra' => ['columns' => ['id_detalle_compra'], 'table' => 'detalle_compra', 'references' => ['id_detalle_compra']],
                'fk_lote_posicion' => ['columns' => ['id_posicion'], 'table' => 'posicion', 'references' => ['id_posicion']],
                'fk_lote_producto' => ['columns' => ['id_producto'], 'table' => 'producto', 'references' => ['id_producto']],
            ],
            'checks' => [
                'ck_lote_codigo_lote' => 'CHAR_LENGTH(TRIM(`codigo_lote`)) > 0',
                'ck_lote_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_lote_estado_valido' => 'BINARY `estado` IN (\'PENDIENTE\', \'ACTIVO\', \'BLOQUEADO\', \'CANCELADO\')',
                'ck_lote_cantidad_inicial' => '`cantidad_inicial` > 0',
                'ck_lote_cantidad_disponible' => '`cantidad_disponible` >= 0',
                'ck_lote_fechas' => '`fecha_fabricacion` IS NULL OR `fecha_vencimiento` IS NULL OR `fecha_fabricacion` <= `fecha_vencimiento`',
                'ck_lote_sin_stock' => '`estado` NOT IN (\'PENDIENTE\', \'CANCELADO\') OR `cantidad_disponible` = 0',
            ],
        ],
        'venta' => [
            'primary' => 'id_venta',
            'columns' => [
                'id_venta' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'fecha' => ['type' => 'd', 'nullable' => false, 'auto' => false, 'default' => null],
                'monto_total' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'hora' => ['type' => 't', 'nullable' => false, 'auto' => false, 'default' => null],
                'nro_comprobante' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_usuario' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_cliente' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_venta_comprobante' => ['nro_comprobante'],
            ],
            'foreign_keys' => [
                'fk_venta_usuario' => ['columns' => ['id_usuario'], 'table' => 'usuario', 'references' => ['id_usuario']],
                'fk_venta_cliente' => ['columns' => ['id_cliente'], 'table' => 'cliente', 'references' => ['id_cliente']],
            ],
            'checks' => [
                'ck_venta_monto_total' => '`monto_total` >= 0',
                'ck_venta_nro_comprobante' => 'CHAR_LENGTH(TRIM(`nro_comprobante`)) > 0',
                'ck_venta_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_venta_estado_valido' => 'BINARY `estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
                'ck_venta_total_positivo' => '`monto_total` > 0',
            ],
        ],
        'detalle_pago' => [
            'primary' => 'id_detalle_pago',
            'columns' => [
                'id_detalle_pago' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'monto' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'fecha_pago' => ['type' => 'dt', 'nullable' => false, 'auto' => false, 'default' => null],
                'referencia_pago' => ['type' => 's', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_tipo_pago' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_venta' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
                'fk_dp_tipo_pago' => ['columns' => ['id_tipo_pago'], 'table' => 'tipo_pago', 'references' => ['id_tipo_pago']],
                'fk_dp_venta' => ['columns' => ['id_venta'], 'table' => 'venta', 'references' => ['id_venta']],
            ],
            'checks' => [
                'ck_dp_monto' => '`monto` >= 0',
                'ck_dp_referencia_pago' => '`referencia_pago` IS NULL OR CHAR_LENGTH(TRIM(`referencia_pago`)) > 0',
                'ck_dp_monto_positivo' => '`monto` > 0',
            ],
        ],
        'detalle_venta' => [
            'primary' => 'id_detalle_venta',
            'columns' => [
                'id_detalle_venta' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'precio_unitario' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'subtotal' => ['type' => 'm', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_venta' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_unidad_comercial' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
            ],
            'foreign_keys' => [
                'fk_dv_venta' => ['columns' => ['id_venta'], 'table' => 'venta', 'references' => ['id_venta']],
                'fk_dv_unidad_comercial' => ['columns' => ['id_unidad_comercial'], 'table' => 'unidad_comercial', 'references' => ['id_unidad_comercial']],
            ],
            'checks' => [
                'ck_dv_precio_unitario' => '`precio_unitario` >= 0',
                'ck_dv_subtotal' => '`subtotal` >= 0',
                'ck_dv_cantidad_positiva' => '`cantidad` > 0',
                'ck_dv_precio_positivo' => '`precio_unitario` > 0',
                'ck_dv_subtotal_exacto' => '`subtotal` = `cantidad` * `precio_unitario`',
            ],
        ],
        'detalle_venta_lote' => [
            'primary' => 'id_detalle_venta_lote',
            'columns' => [
                'id_detalle_venta_lote' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_detalle_venta' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_lote' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_dvl_detalle_lote' => ['id_detalle_venta', 'id_lote'],
            ],
            'foreign_keys' => [
                'fk_dvl_detalle_venta' => ['columns' => ['id_detalle_venta'], 'table' => 'detalle_venta', 'references' => ['id_detalle_venta']],
                'fk_dvl_lote' => ['columns' => ['id_lote'], 'table' => 'lote', 'references' => ['id_lote']],
            ],
            'checks' => [
                'ck_dvl_cantidad_positiva' => '`cantidad` > 0',
            ],
        ],
        'nota_ingreso' => [
            'primary' => 'id_ingreso',
            'columns' => [
                'id_ingreso' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'fecha' => ['type' => 'd', 'nullable' => false, 'auto' => false, 'default' => null],
                'hora' => ['type' => 't', 'nullable' => false, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'motivo' => ['type' => 'x', 'nullable' => false, 'auto' => false, 'default' => null],
                'nro_doc' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'observacion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_usuario' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_ni_documento' => ['nro_doc'],
            ],
            'foreign_keys' => [
                'fk_ni_usuario' => ['columns' => ['id_usuario'], 'table' => 'usuario', 'references' => ['id_usuario']],
            ],
            'checks' => [
                'ck_ni_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_ni_motivo' => 'CHAR_LENGTH(TRIM(`motivo`)) > 0',
                'ck_ni_nro_doc' => 'CHAR_LENGTH(TRIM(`nro_doc`)) > 0',
                'ck_ni_observacion' => '`observacion` IS NULL OR CHAR_LENGTH(TRIM(`observacion`)) > 0',
                'ck_ni_estado_valido' => 'BINARY `estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
            ],
        ],
        'detalle_ingreso' => [
            'primary' => 'id_detalle_ingreso',
            'columns' => [
                'id_detalle_ingreso' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_ingreso' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_lote' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_unidad_comercial' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_di_lote_unidad' => ['id_ingreso', 'id_lote', 'id_unidad_comercial'],
            ],
            'foreign_keys' => [
                'fk_di_nota_ingreso' => ['columns' => ['id_ingreso'], 'table' => 'nota_ingreso', 'references' => ['id_ingreso']],
                'fk_di_lote' => ['columns' => ['id_lote'], 'table' => 'lote', 'references' => ['id_lote']],
                'fk_di_unidad_comercial' => ['columns' => ['id_unidad_comercial'], 'table' => 'unidad_comercial', 'references' => ['id_unidad_comercial']],
            ],
            'checks' => [
                'ck_di_cantidad_positiva' => '`cantidad` > 0',
            ],
        ],
        'nota_egreso' => [
            'primary' => 'id_egreso',
            'columns' => [
                'id_egreso' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'fecha' => ['type' => 'd', 'nullable' => false, 'auto' => false, 'default' => null],
                'hora' => ['type' => 't', 'nullable' => false, 'auto' => false, 'default' => null],
                'motivo' => ['type' => 'x', 'nullable' => false, 'auto' => false, 'default' => null],
                'observacion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'estado' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'nro_doc' => ['type' => 's', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_usuario' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_ne_documento' => ['nro_doc'],
            ],
            'foreign_keys' => [
                'fk_ne_usuario' => ['columns' => ['id_usuario'], 'table' => 'usuario', 'references' => ['id_usuario']],
            ],
            'checks' => [
                'ck_ne_motivo' => 'CHAR_LENGTH(TRIM(`motivo`)) > 0',
                'ck_ne_observacion' => '`observacion` IS NULL OR CHAR_LENGTH(TRIM(`observacion`)) > 0',
                'ck_ne_estado' => 'CHAR_LENGTH(TRIM(`estado`)) > 0',
                'ck_ne_nro_doc' => 'CHAR_LENGTH(TRIM(`nro_doc`)) > 0',
                'ck_ne_estado_valido' => 'BINARY `estado` IN (\'BORRADOR\', \'CONFIRMADA\', \'CANCELADA\')',
            ],
        ],
        'detalle_egreso' => [
            'primary' => 'id_detalle_egreso',
            'columns' => [
                'id_detalle_egreso' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_egreso' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_lote' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_unidad_comercial' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_de_lote_unidad' => ['id_egreso', 'id_lote', 'id_unidad_comercial'],
            ],
            'foreign_keys' => [
                'fk_de_nota_egreso' => ['columns' => ['id_egreso'], 'table' => 'nota_egreso', 'references' => ['id_egreso']],
                'fk_de_lote' => ['columns' => ['id_lote'], 'table' => 'lote', 'references' => ['id_lote']],
                'fk_de_unidad_comercial' => ['columns' => ['id_unidad_comercial'], 'table' => 'unidad_comercial', 'references' => ['id_unidad_comercial']],
            ],
            'checks' => [
                'ck_de_cantidad_positiva' => '`cantidad` > 0',
            ],
        ],
        'existencia_presentacion' => [
            'primary' => 'id_existencia_presentacion',
            'columns' => [
                'id_existencia_presentacion' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_lote' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_producto' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_unidad_comercial' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_ep_lote_unidad' => ['id_lote', 'id_unidad_comercial'],
            ],
            'foreign_keys' => [
                'fk_ep_lote_producto' => ['columns' => ['id_lote', 'id_producto'], 'table' => 'lote', 'references' => ['id_lote', 'id_producto']],
                'fk_ep_unidad_producto' => ['columns' => ['id_unidad_comercial', 'id_producto'], 'table' => 'unidad_comercial', 'references' => ['id_unidad_comercial', 'id_producto']],
            ],
            'checks' => [
                'ck_ep_cantidad' => '`cantidad` >= 0',
            ],
        ],
        'movimiento_presentacion' => [
            'primary' => 'id_movimiento_presentacion',
            'columns' => [
                'id_movimiento_presentacion' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'tipo' => ['type' => 'v30', 'nullable' => false, 'auto' => false, 'default' => null],
                'fecha' => ['type' => 'dt', 'nullable' => false, 'auto' => false, 'default' => null],
                'clave_operacion' => ['type' => 'v150', 'nullable' => false, 'auto' => false, 'default' => null],
                'observacion' => ['type' => 'x', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_usuario' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_compra' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_venta' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_ingreso' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
                'id_egreso' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_mp_operacion' => ['clave_operacion'],
                'uq_mp_compra' => ['id_compra'],
                'uq_mp_ingreso' => ['id_ingreso'],
                'uq_mp_egreso' => ['id_egreso'],
            ],
            'foreign_keys' => [
                'fk_mp_usuario' => ['columns' => ['id_usuario'], 'table' => 'usuario', 'references' => ['id_usuario']],
                'fk_mp_compra' => ['columns' => ['id_compra'], 'table' => 'compra', 'references' => ['id_compra']],
                'fk_mp_venta' => ['columns' => ['id_venta'], 'table' => 'venta', 'references' => ['id_venta']],
                'fk_mp_nota_ingreso' => ['columns' => ['id_ingreso'], 'table' => 'nota_ingreso', 'references' => ['id_ingreso']],
                'fk_mp_nota_egreso' => ['columns' => ['id_egreso'], 'table' => 'nota_egreso', 'references' => ['id_egreso']],
            ],
            'checks' => [
                'ck_mp_tipo' => 'CHAR_LENGTH(TRIM(`tipo`)) > 0',
                'ck_mp_clave_operacion' => 'CHAR_LENGTH(TRIM(`clave_operacion`)) > 0',
                'ck_mp_observacion' => '`observacion` IS NULL OR CHAR_LENGTH(TRIM(`observacion`)) > 0',
                'ck_mp_tipo_valido' => 'BINARY `tipo` IN (\'COMPRA\', \'VENTA\', \'APERTURA\', \'INGRESO\', \'EGRESO\')',
                'ck_mp_documento' => '(`tipo` = \'COMPRA\' AND `id_compra` IS NOT NULL AND `id_venta` IS NULL AND `id_ingreso` IS NULL AND `id_egreso` IS NULL) OR (`tipo` = \'VENTA\' AND `id_compra` IS NULL AND `id_venta` IS NOT NULL AND `id_ingreso` IS NULL AND `id_egreso` IS NULL) OR (`tipo` = \'INGRESO\' AND `id_compra` IS NULL AND `id_venta` IS NULL AND `id_ingreso` IS NOT NULL AND `id_egreso` IS NULL) OR (`tipo` = \'EGRESO\' AND `id_compra` IS NULL AND `id_venta` IS NULL AND `id_ingreso` IS NULL AND `id_egreso` IS NOT NULL) OR (`tipo` = \'APERTURA\' AND `id_compra` IS NULL AND `id_ingreso` IS NULL AND `id_egreso` IS NULL)',
                'ck_mp_salida_unica' => '`tipo` <> \'VENTA\' OR `clave_operacion` = CONCAT(\'VENTA:\', `id_venta`, \':SALIDA\')',
            ],
        ],
        'detalle_movimiento_presentacion' => [
            'primary' => 'id_detalle_movimiento_presentacion',
            'columns' => [
                'id_detalle_movimiento_presentacion' => ['type' => 'q', 'nullable' => false, 'auto' => true, 'default' => null],
                'cantidad' => ['type' => 'i', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_movimiento_presentacion' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_existencia_presentacion' => ['type' => 'q', 'nullable' => false, 'auto' => false, 'default' => null],
                'id_detalle_venta_lote' => ['type' => 'q', 'nullable' => true, 'auto' => false, 'default' => null],
            ],
            'uniques' => [
                'uq_dmp_venta_lote' => ['id_detalle_venta_lote'],
            ],
            'foreign_keys' => [
                'fk_dmp_movimiento_presentacion' => ['columns' => ['id_movimiento_presentacion'], 'table' => 'movimiento_presentacion', 'references' => ['id_movimiento_presentacion']],
                'fk_dmp_existencia_presentacion' => ['columns' => ['id_existencia_presentacion'], 'table' => 'existencia_presentacion', 'references' => ['id_existencia_presentacion']],
                'fk_dmp_detalle_venta_lote' => ['columns' => ['id_detalle_venta_lote'], 'table' => 'detalle_venta_lote', 'references' => ['id_detalle_venta_lote']],
            ],
            'checks' => [
                'ck_dmp_cantidad' => '`cantidad` <> 0',
                'ck_dmp_salida_venta' => '`id_detalle_venta_lote` IS NULL OR `cantidad` < 0',
            ],
        ],
    ],
];
