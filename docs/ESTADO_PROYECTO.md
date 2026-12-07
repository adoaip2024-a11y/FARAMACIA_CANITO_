# Estado de Farmacia Canito

Corte documental del **6 de diciembre de 2026**. La versión funcional activa de XAMPP es `b1ec23a` en `feature/catalogos-farmaceuticos`. La caché tiene **63 rutas** y conserva las seis rutas administrativas de Categorías. La etiqueta `v0.2.0-catalogos` identifica el avance junto con esta documentación. `main` conserva `v0.1.0-base` en `d263c0f`.

## Implementación y comprobaciones

| Área | Implementación | Evidencia y alcance |
|---|---|---|
| Acceso | Login y panel administrativo. El acceso exige usuario, empleado y rol activos. El panel resume ventas y cobros del día, compras por recibir, productos bajo su stock mínimo y lotes con existencias vencidos o que vencen en 90 días | HTTP 200 del login en el navegador habitual. El control de visitante redirigió al login. El resumen del panel se comprobó con datos sintéticos en SQLite; falta revisarlo con los datos reales |
| Categorías | Listado, búsqueda, paginación, alta, edición, estados y eliminación protegida en `/catalogo/categorias/administrar` | Rutas activas. Listado, búsqueda y alta respondieron HTTP 200 con una sesión administrativa existente. El propietario confirmó el funcionamiento de la etapa A |
| Formas farmacéuticas y unidades de medida | Listado, búsqueda, paginación, alta y edición. El menú enlaza a `/catalogo/formas-farmaceuticas/administrar` y `/catalogo/unidades-medida/administrar` | Rutas activas, vistas comprobadas con SELECT en XAMPP y persistencia aprobada en MariaDB desechable. Falta completar el recorrido autenticado en el navegador habitual |
| Productos | Alta, edición, consulta, categoría, forma, medida y unidad base explícita. Protege identidad histórica | Registros sintéticos verificados en copias y formularios renderizados en la instalación activa. Falta comprobar un recorrido autenticado de alta y edición con el propietario |
| Presentaciones | Alta y edición de presentaciones, conversiones enteras, historial e integración con inventario | Persistencia verificada en copia. La habilitación comercial necesita la política del entorno, existencias y precio cuando corresponda |
| Proveedores | Listado y alta/edición dentro del panel Compras | Persistencia verificada en copia. El propietario informó que pudo registrar un proveedor. Queda revisar la edición y el recorrido completo hasta la recepción |
| Compras | Borrador, conciliación de cantidades e importes y recepción completa con lotes e inventario | Persistencia y escenarios integrados en copia. La operación habitual depende de presentaciones y ubicaciones configuradas |
| Inventario | Consultas por producto, lotes, saldos, movimientos, operaciones FIFO y aperturas | Reglas y persistencia verificadas en copia. Falta verificar la operación con la configuración aprobada en el navegador habitual |
| Ventas y pagos | Carrito, asignación FEFO, selección de clientes, salida, comprobante y efectivo, QR o pago mixto | Persistencia e integración verificadas en copia. La aceptación web requiere revisar política, precios, existencias, pagos y comprobantes |
| Clientes | Búsqueda y selección durante la venta, con resolución del cliente genérico | La administración de clientes está pendiente |
| Informes | Consultas y listados de los módulos existentes | Falta definir y desarrollar informes funcionales con los indicadores que apruebe el propietario |

Los cinco accesos principales están en `resources/views/components/admin-header.blade.php`. Catálogo agrupa Categorías, Formas farmacéuticas, Unidades de medida y Productos mediante `resources/views/components/catalogo-nav.blade.php`. Los dos catálogos farmacéuticos comparten cinco definiciones de ruta bajo `/catalogo/{catalogo}/administrar`.

## Evidencias que se pueden reutilizar

- **Etapa A, `78b8bcc`.** 75 pruebas offline con 303 verificaciones y 11 escenarios de persistencia en MariaDB. Incluye duplicados, cambios de estado, permisos y protección de relaciones. La revisión visual usó datos ficticios en escritorio y móvil.
- **Etapas B y C, `b1ec23a`.** 262 pruebas offline con 1.470 aserciones y ocho escenarios reales en MariaDB 10.11.16 desechable con `read_only=1`. Se comprobaron altas, edición, duplicados, exclusión entre conexiones, permisos, conservación de relaciones y registro de un producto con su unidad base. Las 37 tablas pasaron `CHECK TABLE`.
- **Activación en XAMPP.** Se conservaron y verificaron las huellas de las 45 referencias protegidas, incluida la caché de 58 rutas en su respaldo. La candidata de 63 rutas quedó activa. Se revisaron el menú y los formularios de los cuatro catálogos en una comprobación de lectura. Los accesos administrativos sin sesión devolvieron HTTP 302 y el navegador habitual cargó el login con HTTP 200.
- **Módulos anteriores.** Los informes de persistencia registran 10 escenarios de productos, 14 de presentaciones, 15 de inventario, 13 de compras, 20 de ventas y 17 de integración. Los resultados corresponden a copias aisladas y pueden solaparse con otras pruebas.
- **Pruebas en SQLite con el esquema completo (diciembre de 2026).** Entorno: clon de desarrollo, PHPUnit con SQLite en memoria y las 28 tablas del diccionario con sus 118 CHECK y 42 claves foráneas. Alcance: login, panel y administrador inicial, que antes no corrían fuera de MariaDB, y un recorrido HTTP de compra, recepción en dos lotes y venta con apertura de caja y pago dividido. Resultado: pasan. Sin la corrección de la recepción, el recorrido falla con el mismo falso descuadre que se vio en XAMPP. Asunto abierto: la política de presentaciones se sustituye en ese recorrido porque comprueba la identidad del servidor MariaDB.
- **Panel con resumen y alertas (diciembre de 2026).** Entorno: clon de desarrollo, PHPUnit con SQLite en memoria y el esquema completo. Alcance: ventas y cobros por método del día, compras en borrador, stock bajo con lotes bloqueados, vencidos y sin fecha, tramos de vencimiento y límite de ocho filas por lista. Resultado: pasan; la vista se revisó en escritorio y celular con datos ficticios. Asunto abierto: revisar las cifras con los datos reales de XAMPP.
- Las evidencias completas se conservan de forma privada con sus huellas fuera del repositorio. Cada prueba nueva debe indicar entorno, alcance, resultado y asuntos abiertos.

## Trabajo pendiente

1. **Productos.** Completar y mejorar el formulario y los mensajes. Revisar dependencias entre catálogos, la selección de forma y medida, la definición de unidad base y la edición con historial. Verificar alta y edición en el navegador habitual.
2. **Precios.** Revisar dónde se registra y consulta el precio de venta por unidad comercial o presentación. Conservar el importe decimal exacto y comprobar el precio positivo cuando corresponda habilitar la venta. Definir el flujo con el propietario antes de cambiarlo.
3. **Costos de adquisición.** Revisar el registro mediante compras en `detalle_compra.costo_unitario`, los subtotales por presentación y la trazabilidad hasta la recepción. Mantener el costo de cada documento para consultas históricas.
4. **Presentaciones.** Revisar la administración de unidad, tira, blíster, caja y otros envases aprobados. Comprobar unidad base, equivalencias, aperturas e historial. Verificar por separado la política y las habilitaciones de compra y venta.
5. **Clientes.** Diseñar y probar la administración sobre la tabla `cliente` existente, respetando la nulabilidad y las restricciones. Conservar vínculos con ventas y el cliente reservado. Mantener el alcance del selector actual hasta aprobar el nuevo flujo.
6. **Proveedores y compras.** Revisar alta, edición, validación de duplicados y el circuito de borrador, recepción completa, lotes e importes. Probar reintentos y recuperación ante errores.
7. **Configuración comercial.** Aprobar la política para cada presentación en el entorno real. Resolver ubicaciones, tipos de pago, habilitaciones y precios. La configuración versionada de presentaciones arranca con `entornos=[]`. Verificar las aprobaciones que efectivamente existan en cada entorno antes de operar.
8. **Inventario.** Comprobar matriz, saldos físicos y base, ubicaciones, lotes, vencimientos y fraccionamiento. Ensayar movimientos y concurrencia sobre una base desechable.
9. **Ventas, pagos y comprobantes.** Revisar elegibilidad, cantidades vigentes, FEFO, efectivo, QR, mixto, unicidad de comprobantes y cuadre de importes. El flujo QR registra monto y referencia.
10. **Usabilidad e informes.** Revisar formularios en escritorio y móvil, etiquetas, errores y navegación por teclado. Priorizar informes de catálogo, movimientos, existencias y vencimientos, compras y ventas según los requisitos que apruebe el propietario.
11. **Pruebas funcionales completas.** Ejecutar en el navegador habitual los recorridos autenticados y documentar su resultado. Probar las escrituras sintéticas y el circuito comercial completo en una base desechable autorizada.

Antes de empezar otra etapa, parte de una referencia verificada, confirma el alcance con el propietario y conserva las reglas de [Decisiones técnicas](DECISIONES_TECNICAS.md). El inventario de estructura y restricciones está en [Base de datos](BASE_DE_DATOS.md).
