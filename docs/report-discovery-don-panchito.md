# Descubrimiento de reportes de Don Panchito y Blunk

## Fuentes y alcance

- **Don Panchito:** `C:/Users/Trending Pc/Downloads/don_panchito.zip`. Las rutas y líneas de legado de este documento son relativas al ZIP. `views/header.php:119–130` distingue **Reportes → Ventas por Producto** de **Análisis → Ventas por Producto**. El segundo es el encargo de este documento.
- **Esquema legado:** `donpanchito_aldkflasd.zip`, único miembro SQL, líneas 31225–31233. Se consultó solo la definición de `factura_venta`, que confirma que `FECHA` es `DATETIME`. No se restauró la base ni se utilizaron filas de clientes. El directorio del ensayo no hizo falta.
- **Blunk:** código local en `main` al cierre de EDIT-02C2. Las rutas de código indicadas a continuación son relativas al repositorio. La lectura estática verifica las reglas implementadas, no la cobertura de históricos migrados ni resultados con datos reales.
- Los siete reportes legados están en HTML, con gráfica PNG incrustada en los dos análisis. En sus vistas y el pie compartido no se identificaron acciones propias de impresión ni exportaciones Excel, CSV o PDF. Los enlaces de detalle se indican donde existen.

## Reportes del legado

### 1. Diario

**Original.** Resumen de ventas y entradas/salidas del día. Abre en hoy y el formulario requiere inicio y fin para el fragmento filtrado. La tabla «Descripción / Cantidad» tiene orden fijo y enlaces de detalle por clase. El modelo usa el día completo de inicio y de fin. Suma ventas válidas por forma 1 efectivo, 2 cheque, 3 crédito y 4 depósito. Suma pagos activos de crédito (`pago.TIPO=1`), separando método efectivo del total, y cheques depositados en caja (`detalle_banco.caja=1`). Las salidas son compras válidas en efectivo, abonos a proveedores en efectivo y gastos activos (`pago.TIPO=3`, sin filtrar método). Caja chica se muestra aparte. Ventas = suma de las cuatro formas. Ingresos a caja = ventas en efectivo + abonos en efectivo + cheques depositados en caja. Egresos = pagos a proveedores + gastos. En caja = ingresos − egresos. En el fragmento para un solo día, «Utilidad Hoy» suma a «En Caja» únicamente el arrastre negativo de `utilidades` del día anterior. El código descarta ventas inválidas y pagos inactivos. No muestra una partida independiente de devoluciones ni un saldo inicial de caja. El gasto de cualquier método puede reducir «En Caja» y la etiqueta «Utilidad» representa aquí flujo, sin costo de ventas.

Fuentes: `controllers/diarioController.php:9–25`, `models/facturaModel.php:645–706`, `views/diario.php:13–79`, `views/diario2.php:1–85`.

**Blunk.** `ReportController::daily` tiene fecha única y método, detalle de ventas paginado, apertura de sesión, ventas, compras pagadas de caja, gastos y reembolsos confirmados con movimiento de caja. Total de caja = apertura + ventas cobradas en efectivo − reembolsos − compras − gastos. Para un método distinto de efectivo muestra su importe sin sumar la caja. La consulta de gastos del Diario no filtra por estado, a diferencia de Utilidades. No agrega entradas por abonos de cartera ni depósitos de cheques como partidas propias. Fuente: `app/Http/Controllers/ReportController.php:1159–1234`.

**Propuesta.** Extender Diario con rango, manteniendo ventas devengadas, caja por fecha del movimiento y abonos aplicados como conceptos separados. Conciliar `CashRegisterSession`, `CashMovement`, `SalePayment`, `CustomerCreditPayment`, pagos a proveedores y reembolsos enlazados. Separar custodia del repartidor de ingreso a caja. Un cheque pendiente de aplicación o una confirmación puramente administrativa no es dinero recibido en caja. Verificar el efecto neto de gastos anulados contra su movimiento compensatorio y la disponibilidad de los movimientos históricos. Un saldo inicial de rango requiere evidencia de apertura o arrastre, y no equivale a la suma de las aperturas del período.

### 2. Pareto (80-20)

**Original.** Ordena los clientes con facturas válidas por `SUM(TOTAL)` descendente. Toma el 20 % del número de grupos de cliente, redondeado al entero con `number_format`, y divide las ventas de ese grupo entre las ventas válidas de todo el universo; la vista presenta participaciones y enlaces al expediente. El formulario requiere ambas fechas para filtrar, y la carga inicial abarca todo el histórico. El ranking no busca el punto donde el importe acumulado llega al 80 %. El redondeo puede dejar cero filas con uno o dos clientes, no hay desempate estable y las divisiones requieren protección ante totales cero. La identidad se vuelve a consultar por fila. Créditos facturados entran por su importe; los abonos, las facturas inválidas y las devoluciones como partida separada no intervienen.

Fuentes: `controllers/paretoController.php:6–59`, `views/pareto.php:1–52`.

**Blunk y propuesta.** Usar la agrupación de Ventas por Cliente (`ReportController.php:1492–1568`) y documentos comercialmente vigentes. Añadir corte del grupo y porcentajes en una sola agregación, con desempate por identificador y política explícita para ventas sin cliente o universos pequeños. Si se necesita una medición de todo el histórico, definirla como agregado con cobertura declarada; el rango interactivo no debe simular un Pareto histórico al limitarse a tres meses.

### 3. Clientes Nuevos

**Original.** Mide cohortes de primera compra, con mes hasta hoy por defecto y filtro de dos fechas. Localiza `MIN(ID_FACTURA)` de todo el histórico por cliente y aplica después validez y rango a esa factura. Muestra enlace al expediente, nombre, primera fecha e importe vendido al cliente en el período (otra suma de facturas válidas). El resumen compara esa suma con todas las ventas válidas del período y compara el número de nuevos con el total del maestro `cliente`. No se aprecia orden explícito. Una primera factura anulada puede ocultar un cliente con una compra válida posterior; menor ID tampoco prueba menor fecha. El rótulo mensual permanece con rangos distintos y las consultas por fila escalan mal. No intervienen fechas de alta, abonos ni reembolsos por separado.

Fuentes: `controllers/clientesnuevosController.php:6–44`, `views/clientesnuevos.php:11–61`.

**Blunk y propuesta.** Derivar primera venta comercial válida en `Sale` por `customer_id`, con fecha y desempate por identificador. Buscar anteriores al rango con la misma definición de alcance por sucursal y cliente identificable. Si se necesita «nuevo para la empresa», el cálculo requiere autorización para ese alcance o una señal derivada que no exponga otras sucursales. Con migración parcial, etiquetar «primera compra registrada» y declarar fecha de cobertura. Acordar si se conserva el maestro como denominador o se ofrece otra métrica con otro nombre.

### 4. Clientes Salidas

**Original.** Lista clientes recurrentes inactivos. No ofrece filtro de fechas. Selecciona `MAX(ID_FACTURA)` histórico por cliente, exige que esa factura sea válida y hace una segunda consulta por cliente para contar todas las válidas. Exige **más de cinco** facturas válidas y **más de 60** días desde la última, calculados en PHP mediante segundos divididos por 86.400 y truncados. Muestra acceso al expediente, nombre, última fecha y días, sin orden explícito. Una factura inválida de ID mayor puede excluir una inactividad real. El cálculo depende del reloj del servidor y concatena medianoche a un valor `DATETIME`, con riesgo de fecha inválida si contiene hora. No cambia el estado del cliente ni usa el saldo, abonos o devoluciones como señales.

Fuentes: `controllers/clientessalidasController.php:6–18`, `views/clientessalidas.php:4–40`.

**Blunk y propuesta.** Obtener última venta válida y conteo acumulado por cliente a una fecha de corte local, en una sola agrupación. Conservar los umbrales estrictos, ordenar por inactividad y mantener el histórico necesario para ambos criterios. Una ventana de tres meses para consultar resultados no sustituye el conteo histórico. Si falta historial, mostrar que la población puede estar subestimada.

### 5. Constancia

**Original.** Ordena clientes por un índice de frecuencia, volumen y antigüedad. Agrupa facturas válidas por cliente, calcula conteo y suma, y muestra expediente, cliente, facturas, ventas, días e índice con cinco decimales. Sin filtro toma todo el histórico. Con ambas fechas, la primera venta usada es la menor fecha **dentro** del rango. Índice = `(ventas / días) / (días / facturas)` = `ventas × facturas / días²`. El índice usa días hasta `NOW()` incluso con filtro, pero la columna días usa la fecha final si hay filtro. Esto altera rankings históricos al cambiar el día de consulta. Si los días son cero, hay división por cero. No hay desempate ni ajustes explícitos por abonos o devoluciones; se vuelven a consultar nombres por fila.

Fuentes: `controllers/constanciaController.php:6–67`, `views/constancia.php:1–36`.

**Blunk y propuesta.** Reutilizar la agregación por venta y cliente, con fecha de referencia común al índice y a la columna, y «sin base» cuando días = 0. Confirmar con negocio si se mantiene la primera venta del período o se requiere antigüedad real, que depende del histórico previo. La corrección del reloj y la decisión sobre antigüedad deben quedar explícitas al comparar con Don Panchito.

### 6. Análisis de Ventas por Producto

**Original.** Gráfica de cantidades por producto. El formulario propaga fechas al iframe y la gráfica usa mes hasta hoy sin parámetros. Une detalle, factura y producto; suma `CANTIDAD` con `TIPO_MOVIMIENTO=1` y factura válida, agrupa por ID de producto y ordena por cantidad descendente. Nombre y cantidad son las dimensiones visibles; sin ingresos, costes, dinero cobrado ni devoluciones por separado. Sin conversión de unidades, no es válido comparar cantidades de distintas medidas como si fueran equivalentes. La gráfica tiene tamaño fijo y los scripts usan `mysql_*`; no son una base ejecutable en PHP actual. El reporte tabular `reporteproductos` es otro flujo.

Fuentes: `controllers/ventaporproductoController.php:1–5`, `views/ventaporproducto.php:1–19`, `grafica2.php:6–34,38–72`, `controllers/reporteproductosController.php:7–38`, `views/reporte2.php:10–74`.

**Blunk y propuesta.** Reutilizar Ventas de Productos detallado y resumido (`ReportController.php:1569–1699`) sobre `SaleItem`, producto y cantidad histórica. Añadir gráfica al mismo conjunto de datos que tabla y exportación. Conservar medida/presentación y precisión decimal; si se ofrece una vista neta de devoluciones, rotularla y verificar el origen de las cantidades devueltas. No sumar unidades heterogéneas.

### 7. Análisis de Ventas Global

**Original.** Tabla mensual y gráfica de tres series para el año calendario vigente y los dos previos, determinados por el servidor, sin filtro de fechas visible. Suma `CANTIDAD` por mes en ventas válidas, movimiento 1 y `producto.MEDIDA=3`, identificado como **Quintales** en el reporte tabular. Los meses se presentan de enero a diciembre; la tabla pone primero el año más antiguo y la gráfica construye las series desde el vigente. No mide valor de ventas, cobros, abonos ni reembolsos por separado. Duplica consultas entre tabla y gráfica. La gráfica rellena meses ausentes con cero y ambas implementaciones usan `count()` sobre valores escalares, incompatible con PHP moderno. La tabla lee índices de meses que pueden estar ausentes.

Fuentes: `controllers/ventaglobalController.php:1–5`, `views/ventaglobal.php:12–109`, `grafica3.php:6–79,83–121`, `views/reporte2.php:24–35`.

**Blunk y propuesta.** Agregar `SaleItem` por mes local a partir de ventas vigentes. Bloqueante para paridad: verificar que las presentaciones y cantidades históricas permiten identificar o convertir a quintales de forma verificable; no deducirlo de nombres de productos. Acordar un comparativo de agregados de tres años separado de rangos de detalle limitados. Diferenciar meses sin ventas de meses sin cobertura histórica o todavía futuros.

**Defecto compartido de fechas.** Pareto, Clientes Nuevos, Constancia y Análisis por Producto interpolan fechas `Y-m-d` en `BETWEEN` sobre `factura_venta.FECHA DATETIME`. El extremo final queda en medianoche y no incluye el resto del día. Diario añade horas explícitamente; el análisis global usa año y mes. En Blunk debe compartirse una ventana local completa por consulta y exportación, con límites UTC.

## Reportes basados en Blunk

### 8. Gastos

**Actual.** `CashExpense` tiene estado activo/anulado, sucursal, sesión, autor, categoría y cancelación. `CashRegisterController` vincula la salida a caja y conserva el gasto al anularlo. El Diario suma egresos y Utilidades deduce gastos de caja activos. Estas fuentes no demuestran un libro completo de gastos devengados.

Fuentes: `app/Models/CashExpense.php:10–61`, `app/Http/Controllers/CashRegisterController.php:158–243`, `app/Http/Controllers/ReportController.php:1206–1208,1261–1267`.

**Propuesta.** Reporte con rango, sucursal autorizada, categoría, sesión, estado y operador. Mostrar fecha local, concepto, categoría, importe, moneda y referencia de caja. Totales por categoría/moneda y detalle ordenado por fecha e ID. Distinguir vista de gastos registrados/activos de flujo por fecha de movimiento y reversión. No volver a sumar el asiento de caja asociado al mismo gasto ni convertir compras, pagos a proveedores o devoluciones de venta en gastos operativos por defecto. Reutilizar exportación de reportes; mostrar anulaciones para auditoría sin sumarlas como gastos vigentes.

### 9. Reporte de Confirmaciones

**Actual.** La central ya tiene estado, fecha, sucursal, método, tipo, cliente/proveedor, usuarios, documento y referencia. Lista por fecha de registro e ID, 30 por página. Muestra pendientes por moneda/tipo con importe, observadas por conteo y confirmaciones por fecha de evento, con respaldo en campos históricos de fecha sin hora. Exporta CSV de registros por fecha de registro y escapa entradas de fórmula. El permiso de lectura protege lista y CSV. Los indicadores y el detalle usan criterios distintos: sin fecha la lista/CSV no se acotan, y el indicador de confirmaciones usa el mes actual por defecto. Con un solo extremo puede abrirse hasta 1900 o 9999 y no hay límite trimestral propio. El conteo de eventos mide transiciones, de modo que volver a confirmar puede contar más de una vez.

Fuentes: `routes/web.php:184–191`, `app/Http/Controllers/PaymentConfirmationController.php:21–59,144–167,180–242`.

**Propuesta.** Añadir vista de reporte de solo lectura reutilizando `PaymentConfirmation`, `PaymentConfirmationEvent`, sus filtros, catálogo y alcance. Definir explícitamente fecha de alta, fecha de transición o estado al corte, y si la métrica cuenta eventos o documentos distintos. Mostrar moneda, estado administrativo y, cuando proceda, estado financiero del cheque diferido consultando el origen. Agrupar importes por moneda. Evitar sumar como nuevo pago una confirmación de un cobro histórico o de una venta corregida. Acotar el nuevo reporte con el rango común y mantener el histórico consultable en el flujo operativo autorizado.

### 10. Análisis de Utilidades

**Actual.** Utilidades lista venta, fecha, cliente, total, costo y utilidad en sucursal activa. Suma `Sale.total`, `SaleItem.total_cost` y `SaleItem.profit_amount` de ventas completadas o históricas sin estado. Reporta margen = utilidad / total de ventas × 100 y «utilidad después de gastos» = utilidad de líneas menos gastos de caja activos. Esa consulta no descuenta reembolsos por separado ni señala líneas sin costo; las sumas pueden ocultar ausencias. El análisis de productos ya detecta líneas con costo/utilidad incompletos.

Fuentes: `app/Http/Controllers/ReportController.php:671–678,706–717,1236–1300`, `app/Models/SaleItem.php:18–40`.

**Propuesta.** Utilidad bruta = ingresos netos reconocidos menos costo de ventas trazable. Margen bruto = utilidad bruta / ingresos netos, con «sin base» cuando el denominador sea cero. Conciliar base fiscal, impuestos, descuentos, devoluciones, venta vigente y costo histórico antes de llamar «netos» a los ingresos. El margen histórico debe indicar cobertura de costos; no sustituir costos faltantes por precios/costos actuales. Una vista después de gastos registrados puede restar solo los gastos compatibles y mostrar su alcance. La utilidad neta requiere evidencia de que se cubren todos los egresos y ajustes pertinentes, incluidos gastos fuera de caja, devengos e impuestos, que las fuentes revisadas no proporcionan. Los abonos recuperan saldo y no son un segundo ingreso de ventas.

## Dependencias comunes y orden

1. **Base compartida.** Reutilizar `BranchReportScope`, permisos por reporte y `reports.export`, `ReportDateRange` y `resources/js/lib/reportDateRange.ts`. Limitar filtros generales y exportaciones a tres meses naturales sin desbordar fin de mes ni truncar silenciosamente. Usar días locales de tenant y moneda original, sin agregar monedas distintas. Tabla, totales y Excel/CSV/PDF deben compartir consulta, filtros y orden. Reutilizar `ReportController::export`, con permiso del informe y de exportación, protección CSV y fallo explícito al superar límites. Referencias: `routes/web.php:725–751`, `app/Support/Reports/BranchReportScope.php`, `app/Support/Reports/ReportDateRange.php:42–113`, `app/Http/Controllers/ReportController.php:1797–1812,1844–1958`.
2. **Hechos comerciales y financieros separados.** Para ventas, cantidades y costos usar una única venta comercial vigente siguiendo el criterio de Ventas, manteniendo la fecha histórica reconocida del hecho. Para cobros, devoluciones y abonos consultar sus movimientos y fechas originales; preservar pagos válidos ligados a una venta sustituida mediante `RouteCommercialCorrection::recognizedPayment()` o `historicalSaleIdsFor()` donde corresponda. Contar cada movimiento por su identidad, separar caja/custodia/cartera y no esconder una devolución asociada al original. Referencias: `app/Models/RouteCommercialCorrection.php:23–54`, `app/Http/Controllers/ReportController.php:105–205,1191–1215`.
3. **Primera entrega:** Gastos y Confirmaciones reutilizan fuentes existentes. Después extender Diario con una conciliación explícita de entradas y salidas, y Utilidades con bases y cobertura de costos verificadas.
4. **Cohortes y producto:** entregar Pareto y Análisis por Producto sobre agregaciones existentes. Implementar Clientes Nuevos, Salidas y Constancia compartiendo la base de cliente y fechas, tras confirmar cobertura anterior al rango. Completar Análisis Global después de validar quintales y acordar el comparativo trianual agregado. Verificar estos contratos con datos aislados antes de usar los resultados como indicadores históricos.

## Alcance contable implementado en REP-B

- **Diario:** el importe comercial vigente conserva la fecha de la venta original en una cadena de corrección verificable. El desglose recupera componentes históricos reconocidos y los cobros posteriores de ruta tienen su propia fecha y origen. El flujo efectivo usa movimientos de caja identificados por su ID. La custodia y sus devoluciones quedan separadas de la liquidación física en caja. Las aperturas y los ajustes de cierre no se suman al flujo. Los saldos de libro requieren una sola sesión pertinente, apertura conciliable y movimientos atribuibles a ella. Un saldo de libro no acredita un arqueo físico.
- **Utilidades:** la diferencia y el margen registrados usan el total después de descuentos en ventas vigentes cuyo detalle concilia con la cabecera y tiene costos históricos positivos. Los costos cero o ausentes tienen cobertura insuficiente. La devolución de un excedente de ruta liquida un pago y la reducción comercial ya está en la venta sustitutiva. Una devolución sin desglose de ingreso y costo en una venta vigente impide medir su rentabilidad. El resultado después de gastos activos exige cobertura de todo el conjunto seleccionado. Las fuentes disponibles no permiten certificar una base fiscal neta uniforme entre ingresos y costos; por ello la utilidad bruta contable permanece como no determinada.
- **Cobertura histórica:** los importes de ventas, caja y gastos usan la moneda configurada para la empresa. Estos registros no conservan una moneda individual para reconstruir cambios de moneda históricos. Los reportes tampoco completan movimientos de caja ausentes ni reclasifican registros antiguos sin evidencia.

## Alcance implementado en REP-C

- **Pareto:** agrupa por ID de cliente dentro de la sucursal elegida. Separa Consumidor Final genérico y ventas sin ficha de cliente. Usa importes comerciales vigentes después de descuentos en una sola moneda. El 20 % superior se redondea hacia arriba y el umbral del 80 % se evalúa sobre el acumulado exacto. Los porcentajes quedan sin determinar cuando el total identificado es cero o hay bases negativas.
- **Productos:** la medida se toma de una declaración explícita de un documento certificado, conciliada con descripción, cantidad e importe de la línea histórica. `UNI` es el valor genérico que emite Blunk y queda sin medida verificable. Esas cantidades se muestran por producto y nombre histórico sin compararlas entre productos ni agregarlas a una medida verificada. Las devoluciones de excedentes por corrección ya están reflejadas comercialmente en la venta vigente. Las devoluciones sin desglose por línea se muestran aparte, sin estimar cantidades devueltas.
- **Moneda y gráfica:** ambos reportes separan las monedas fiscales documentadas. Para ventas sin esa evidencia se usa la moneda de la empresa. El ranking del Pareto y el detalle del análisis de productos se conservan completos dentro del filtro. Las gráficas limitan a 100 tramos del acumulado de clientes y 12 filas de productos.

## Alcance implementado en REP-D

- **Cobertura disponible:** el esquema de ventas y el modelo `Sale` registran transacciones, sin un indicador auditado de inicio, continuidad o completitud histórica por sucursal. La tabla `historical_product_purchase_costs` acredita costos de compras, no cobertura de ventas. El ensayo y el respaldo del legado no acreditan qué períodos están completos en Blunk. Los reportes usan los registros existentes y no designan clientes nuevos acreditados ni una antigüedad real.
- **Clientes nuevos:** el alcance es la sucursal elegida. La primera compra se busca hasta el fin del rango entre las ventas vigentes de todas las monedas, por fecha comercial y luego ID. La cohorte y sus porcentajes se publican sobre compradores y ventas del período en la moneda seleccionada.
- **Clientes salidas:** la última compra, el conteo y los días naturales se calculan hasta el corte local con todo el historial disponible de la sucursal. Los umbrales son estrictos. Los montos históricos se mantienen separados por moneda. El corte usa la fecha comercial reconocida y la vigencia actual de la venta, no una reconstrucción de su estado en aquella fecha.
- **Constancia:** el índice mide intensidad comercial en la moneda seleccionada. Usa importes, compras y primera fecha del período, divididos por los días al cuadrado hasta la fecha final. Con cero días queda sin determinar. La antigüedad observada se calcula separadamente usando la primera compra registrada en el histórico de la sucursal.

## Alcance implementado en REP-E

- **Ventana fija:** el comparativo usa el año local actual y los dos anteriores. SQL devuelve agregados mensuales. El mes en curso se compara hasta el mismo día de cada año, limitado al fin de mes cuando corresponda. Se presentan aparte los totales anuales registrados y los acumulados al corte comparable. Las variaciones usan los valores observados; requieren ambos importes y el porcentaje requiere una base distinta de cero.
- **Cobertura:** se distinguen los meses futuros, los períodos sin registros que acrediten cobertura y los períodos con actividad de la sucursal pero sin registros para el filtro. Los totales son observados y se acompañan de los meses con registros. Las ventas sin moneda fiscal registrada se atribuyen a la moneda de la empresa. Las devoluciones sin desglose se muestran aparte; una devolución de excedente por corrección no reduce otra vez el importe de la venta vigente.
- **Quintales:** el contrato externo `C:/laragon/www/blunk-ferrymas-migrator/docs/migrations/don-panchito-mapping.md:94,111` identifica `producto.MEDIDA=3` como quintales y prescribe conservar la medida en archivo sin multiplicar cantidades. El esquema `legacy_product_maps` del migrador vincula catálogos y admite datos de archivo. No acredita la medida en una línea de venta de Blunk. El código local del migrador no incluye una fuente Don Panchito que demuestre esa proyección. REP-E compara declaraciones explícitas `QUINTAL` o `QUINTALES` que concilian con la línea de un documento certificado. No convierte códigos de otras convenciones ni deduce equivalencias con `UNI`, nombres o cantidades de inventario. Las líneas sin medida verificable y las ventas sin detalle se indican por separado.
