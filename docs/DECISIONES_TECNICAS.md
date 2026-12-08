# Decisiones técnicas y reglas aprobadas

Reglas vigentes al 2026-12-06. Las operaciones sobre una base requieren una autorización de su propietario.

## Estructura y autenticación

- 28 clases conceptuales del negocio, 37 tablas físicas con las nueve auxiliares de Laravel. Esquema validado: 37 PK, 42 FK, 25 UNIQUE del negocio más dos de Laravel, y 118 CHECK. Historial validado: 41 migraciones.
- Diseño de la base cerrado (reiterado por el propietario en diciembre de 2026): está prohibido cambiar o modificar el diseño de la base, agregar tablas (clases) o columnas (atributos). Toda funcionalidad nueva usa las tablas y columnas existentes; si no alcanza, detenerse y consultar.
- `User` usa `usuario`, PK `id_usuario`, acceso por `login`, contraseña `password` con hash Laravel y sin timestamps. No crear un segundo modelo `Usuario`.
- Usuario, empleado y rol deben estar ACTIVO; el administrador se reconoce mediante el rol aprobado, no por un ID arbitrario.
- Normalización central de login: `User::normalizeLogin()`, minúsculas UTF-8 y recorte de espacios exteriores. No cambiarla solo en uno de los puntos de creación, modificación o autenticación.
- `remember_token` se conserva físicamente por compatibilidad, pero el modelo no lo usa. No eliminarlo ni cambiar valores existentes por rutina.
- Conservar las tres migraciones originales de Laravel y sus dos UNIQUE (`users.email`, `failed_jobs.uuid`). No utilizar la tabla auxiliar `users` para reemplazar `usuario`.
- Administración del personal (diciembre de 2026): `/personal` registra y edita empleados en `empleado` y crea su cuenta en `usuario` (una por empleado), con un rol existente y ACTIVO de `rol`. No se agregan tablas, columnas ni roles. No se elimina a nadie porque compras, ventas y movimientos guardan el usuario: se desactiva el empleado o la cuenta. El login nuevo usa `User::normalizeLogin()` y admite un nombre de 3 a 50 caracteres (letras sin tilde, números, punto, guion y guion bajo) o un correo electrónico válido, como el de la cuenta inicial del administrador; la primera versión rechazaba los correos y se corrigió tras la prueba del propietario. Un administrador no puede desactivar su propio registro ni su cuenta, ni cambiar su rol, y el sistema siempre conserva un administrador activo. Las cuentas afectadas se bloquean en orden y se vuelve a comprobar a quien actúa dentro de la transacción. Los cambios de cuenta quedan en el registro de Laravel sin contraseñas.
- Actualización de Personal (7 de diciembre de 2026). Un administrador activo puede registrar cargos desde Personal o desde la ficha de otro empleado. Cada cargo se guarda como rol activo en la tabla existente y se asigna a la cuenta del empleado. Crear el cargo y asignarlo son dos acciones independientes. Los módulos administrativos conservan su comprobación de acceso y las cuentas nuevas reciben los permisos vigentes de su rol.
- Acceso del vendedor (8 de diciembre de 2026). Las cuentas activas con cargo Vendedor, comparado sin distinguir mayúsculas, pueden registrar ventas y pagos y consultar sus propios comprobantes. El servidor filtra por el usuario de la sesión en el listado, el detalle y la impresión. La apertura de empaques para una venta se registra dentro de la transacción de esa venta. Los ajustes manuales de inventario y la administración de empleados, compras, precios y métodos de pago requieren Administrador. Los demás cargos activos tienen una página de cuenta propia.
- Contraseñas (diciembre de 2026): cada cuenta activa cambia la suya en `/cuenta/contrasena` con la contraseña actual; cinco intentos fallidos la bloquean cinco minutos. El administrador restablece la de otra cuenta, no la propia. Una contraseña nueva tiene al menos 8 caracteres, una letra y un número, y como máximo 72 bytes porque bcrypt ignora el resto. Siempre se guarda con `Hash::make`. Si las sesiones usan el driver `database`, al cambiar o restablecer una contraseña, o al desactivar una cuenta o un empleado, se borran las demás sesiones de esa cuenta en la tabla `sessions`; con otro driver, la desactivación actúa en la siguiente petición.

## Producto y presentaciones

- `FORMA_FARMACEUTICA` expresa forma farmacéutica; `UMEDIDA` expresa mg, g, mL, etc.; `UNIDAD_COMERCIAL` expresa caja, tira, tableta, frasco, ampolla, tubo o envase.
- Concentración y contenido son textos que incluyen las magnitudes necesarias. Un solo `id_medida` no convierte ni representa automáticamente dos magnitudes diferentes.
- El código de barras pertenece exclusivamente a `unidad_comercial`, es opcional y único. `producto.cod_barra` se retiró en la adecuación.
- Cada producto se registra junto con exactamente una unidad base en una transacción. Se identifica mediante `es_unidad_base=1`; no se deduce por nombre ni por ser el único factor 1.
- Varias presentaciones físicamente diferentes pueden tener factor 1: caja de una ampolla y ampolla individual. `producto_base_unico` es STORED y deriva de `CASE WHEN es_unidad_base = 1 THEN id_producto ELSE NULL END` para limitar las bases.
- `cantidad_base = cantidad_comercial × factor_conversion_base`. El factor es un entero positivo. Para abrir: `unidades_destino = factor_origen / factor_destino`, con división exacta y cociente positivo.
- Destino inmediato de fraccionamiento del mismo producto; prohibidos autociclos, ciclos y cadenas incompatibles. La unidad base no tiene destino de fraccionamiento.
- Jarabes, gotas, cremas y pomadas se venden por envase completo. Pueden comprarse cajas de varios envases; el envase sigue siendo la unidad base. No se vende contenido por mL o por gotas.
- No inferir ampolla a partir de «solución inyectable» ni deducir reglas mediante fragmentos de nombres. La política central versionada identifica entorno, producto y presentación explícitos y distingue ampolla, vial, frasco, tubo, etc.
- `estado`, `habilitada_compra` y `habilitada_venta` son independientes. Las presentaciones adicionales nuevas comienzan INACTIVO y con ambas habilitaciones en cero. La base se crea ACTIVO con factor 1, sin habilitaciones comerciales ni precio.
- El precio de venta pertenece a cada presentación en `unidad_comercial.precio_venta`, `DECIMAL(18,4)`. Puede quedar en NULL mientras la venta esté deshabilitada. Una presentación vendible necesita precio positivo. La configuración del precio y la habilitación comercial se comprueban por separado.
- Presentación de importes (diciembre de 2026, a pedido del propietario): precios, costos, subtotales, totales y pagos se muestran con dos decimales (12.50). La base sigue guardando `DECIMAL(18,4)` sin cambios y las reglas de ingreso no cambian. Si un importe guardado tiene un tercer o cuarto decimal distinto de cero, se muestra completo (0.125) para no ocultarlo ni redondearlo. El precio esperado que envía Nueva venta conserva el valor guardado.
- La política necesita aprobación por entorno y los ID reales de ese entorno. No copiar IDs de pruebas a producción. No eludir el control para llenar los selectores de compras o ventas.

## Historial y existencias

- No eliminar productos o presentaciones históricas. No reinterpretar factores ni destinos ya utilizados; un cambio de embalaje requiere una nueva presentación.
- No desactivar presentaciones con existencias positivas ni la unidad base de un producto activo.
- Una presentación nueva inicializa existencias en cero para los lotes del producto; un lote nuevo inicializa la matriz de presentaciones. No cambiar saldos anteriores ni generar movimientos ficticios.
- `existencia_presentacion` mantiene cantidades físicas no negativas por lote/presentación. Las FK compuestas incluyen el producto para impedir mezclas entre medicamentos.
- Las cantidades base y existencias físicas deben cuadrar mediante sus factores. `cantidad_inicial` representa la entrada original del lote, no su saldo corriente; el inventario inicial puede combinar cajas, tiras y unidades sueltas.
- Lote de compra: `id_detalle_compra` identifica el origen. Lote de inventario inicial: esa FK puede ser NULL y su origen se documenta mediante nota INVENTARIO_INICIAL. No crear compras ficticias ni permitir doble origen o doble contabilización.
- `requiere_vencimiento` determina cuándo es obligatoria `fecha_vencimiento`. No vender lotes vencidos ni omitir fecha cuando el producto la requiere.
- Bloqueo manual de lotes (diciembre de 2026): desde la página del lote, un administrador pasa un lote de ACTIVO a BLOQUEADO y de vuelta. Solo cambia `lote.estado`; existencias, cantidades y movimientos no cambian, y no se agregan tablas ni columnas. Ventas y salidas FIFO usan solo lotes ACTIVO. No se desbloquea un lote vencido ni uno sin fecha cuando el producto la exige; un lote que vence hoy sí. PENDIENTE y CANCELADO no se cambian desde ahí. Como la base no guarda quién ni cuándo, el cambio queda en el registro de Laravel (`storage/logs`).
- Alertas del Panel (diciembre de 2026): son de solo lectura y no cambian existencias. Stock bajo compara `producto.stock_minimo` con la suma de `lote.cantidad_disponible` de los lotes utilizables (ACTIVO, no vencidos y con fecha si el producto la exige), solo en productos ACTIVO con mínimo mayor que cero. Vencimientos lista los lotes con existencias, de cualquier estado, vencidos o que vencen dentro de 90 días, en tramos de 0 a 30, 31 a 60 y 61 a 90 días; un lote que vence hoy todavía cuenta como vigente. Ventas y cobros de hoy suman solo ventas CONFIRMADA con `venta.fecha` igual a la fecha de La Paz.

## Compras

- Proveedores pertenecen al módulo Compras, no al formulario de producto.
- Primera versión: recepción completa en una sola operación; no se admiten recepciones parciales.
- Cada detalle debe tener lotes del producto correcto. La suma de `lote.cantidad_inicial` equivale a cantidad comercial comprada por factor base.
- Compra BORRADOR no mueve stock; confirmar exige todos los detalles y lotes, importes calculados en servidor y actualización de inventario en una transacción.
- `SUM(detalle_compra.subtotal) = compra.monto_total`.
- `detalle_compra.costo_unitario` conserva el costo de adquisición por presentación y documento. Se calcula el subtotal con cantidad comercial y costo unitario exactos. El costo histórico permanece asociado a su detalle de compra.
- Documento del proveedor completo, incluida serie/prefijo/sucursal: UNIQUE `(id_proveedor, nro_documento)`.
- No implementar pagos a proveedores ni crédito como si estuvieran aprobados.

## Ventas, clientes y pagos

- Vender solo productos y presentaciones activas, habilitadas para venta, clasificadas y con matriz completa y precio positivo.
- Ventas usa FEFO: vence primero; desempate por recepción e `id_lote`. El servicio de inventario conserva operaciones FIFO explícitas; no cambiar ambos criterios indiscriminadamente.
- Las salidas deben corresponder a producto, lote y presentación, con cantidades físicas disponibles. Nunca stock negativo.
- Cabecera, detalles, asignaciones por lote, aperturas, movimiento principal, existencias y pagos se confirman en una transacción.
- Una venta tiene un movimiento principal VENTA y puede tener varios movimientos APERTURA independientes; no imponer UNIQUE simple sobre `id_venta`.
- Cada APERTURA elemental tiene exactamente dos líneas: salida del origen y entrada del destino, mismo lote/producto y conservación exacta de unidades base.
- Movimientos: COMPRA/INGRESO positivos; VENTA/EGRESO negativos. `detalle_movimiento_presentacion.cantidad` es BIGINT con signo. Las existencias y cantidades base son BIGINT UNSIGNED.
- `SUM(detalle_venta.subtotal) = venta.monto_total = SUM(detalle_pago.monto)`; dinero calculado en servidor, sin FLOAT.
- Efectivo, QR o mixto. No pagos parciales, crédito, devoluciones ni notas de crédito en el alcance implementado. QR registra monto/referencia; no afirmar que exista conciliación bancaria automática.
- Actualización (diciembre de 2026, autorizada por el propietario): los métodos de pago se administran en Ventas → Métodos de pago y se pueden agregar otros además de Efectivo y QR, por ejemplo Tarjeta. Una venta se cobra con un método activo o se divide entre dos métodos activos distintos, siempre por el total exacto; siguen fuera del alcance los pagos parciales y el crédito. Cada método se reconoce por su nombre normalizado (mayúsculas y espacios simples), por eso no se renombra; se activa, se desactiva o, si no tiene pagos, se elimina. Los métodos distintos de Efectivo admiten una referencia opcional, sin conciliación automática. Sin cambios en la base de datos.
- Comprobante completo, incluida serie/prefijo cuando corresponda: UNIQUE de `venta.nro_comprobante`; conservarlo ante reintentos.
- Comprobante de venta (diciembre de 2026, a pedido del propietario): hoja A4 en `/ventas/{venta}/comprobante`, para ver en pantalla y guardar como PDF desde el navegador. No se imprime en ticket. Solo lee datos ya guardados: número, fecha y hora, cliente, empleado, productos con lote y vencimiento, total y pagos. Indica que es un comprobante interno y que no reemplaza a la factura. Si la venta no está CONFIRMADA, avisa que el comprobante no es válido.
- Se pueden seleccionar clientes registrados y resolver un único «Cliente no registrado». Esto no constituye un CRUD administrativo de clientes: sigue pendiente.

## Categorías y catálogos farmacéuticos

- Categoría: nombre obligatorio, descripción opcional y estado ACTIVO/INACTIVO. Conservar asociaciones al desactivarla. Una categoría con productos no se elimina.
- La tabla no tiene UNIQUE(nombre). El servicio serializa sus escritores con `GET_LOCK` y vuelve a comprobar duplicados dentro de la transacción. SQL externo que omita ese servicio puede omitir esta regla.
- Las formas farmacéuticas tienen nombre y descripción opcional. Las medidas tienen nombre y sigla obligatorios. La administración permite alta y edición con las claves físicas existentes.
- Formas y medidas comprueban duplicados de nombre, y medidas también de sigla, dentro de transacciones con bloqueo por base y tabla. La detección utiliza la colación de MariaDB y protege las operaciones que pasan por el servicio. Las relaciones de productos se conservan al editar y las FK aplican `RESTRICT`.
- El alta de producto toma una categoría activa y exige una forma y una medida existentes. La edición permite conservar una categoría inactiva ya vinculada. La identidad farmacéutica de un producto con historial conserva las restricciones aprobadas.

## Seguridad operativa

- No desactivar controles globales de un servidor compartido para facilitar pruebas. No trasladar automáticamente los controles I4 del laboratorio a XAMPP 3306.
- DDL de MariaDB puede quedar parcialmente aplicado. Un rollback Laravel no garantiza revertir un ALTER/CREATE; detenerse y conservar evidencia ante fallos.
- Un revert de Git no revierte migraciones ni datos. Código y base necesitan procedimientos de recuperación separados y previamente verificados.
