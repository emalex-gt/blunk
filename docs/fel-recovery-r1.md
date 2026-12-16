# FEL-RECOVERY-R1

## Auditoría y alcance

La versión productiva de referencia, `6396021`, ya permitía aceptar una constancia provisional. El `main` local añade reserva durable del envío, bloqueo de sesión PostgreSQL y un reintento que consulta la referencia original. La consulta individual perdía datos de `RESPONSE[0]`, trataba cualquier resultado negativo del adaptador como ausencia y registraba la recuperación como si fuera fecha de certificación. La respuesta `INT-002/5024` no permite distinguir el incidente de una referencia inexistente. Los dos formatos de fecha funcionaron para el DTE de control. Los plazos configurados de conexión, autenticación, consulta y certificación se conservan.

| Tarea | Estado | Alcance |
|---|---|---|
| 01 Reporte diario | Implementada | Super Admin puede buscar con la fecha fiscal congelada. El calendario es Guatemala. Una coincidencia exacta y única lleva al GetDocument existente. La ausencia queda como evidencia independiente. Las consultas diarias son bajo demanda y sin caché de evidencia. |
| 02 Identidad | Implementada | Campos de la fila individual, XML y acuses. Emisor, receptor, importe decimal, moneda, tipo, referencia, emisión, UUID y estado deben corresponder. La fecha fiscal recuperada permanece nula cuando falta. |
| 03 Resultados | Implementada | Candidatos verificables, ausencias explícitas, resultados técnicos, múltiples filas, datos inválidos y discrepancias se procesan por separado. Solo las ausencias explícitas cuentan, separadas por al menos cinco minutos. Tres negativas llevan a revisión fiscal. |
| 04 Recuperación administrativa | Implementada con límites | UUID, motivo y actor. La consulta debe demostrar su vínculo con la referencia original. La descarga de XML por sí sola no acredita vigencia. |
| 05 Logs | Implementada para las rutas modificadas | Se registran códigos técnicos y presencia de datos. El XML, los acuses completos y la evidencia del proveedor quedan en los registros fiscales, fuera del listado. |
| 06 Super Admin | Implementada | El listado distingue último intento, negativa válida, resultado, próxima consulta, revisión por UUID y cierre interno. Las intenciones se agrupan por fila en móvil y se conserva la tabla en escritorio. Revisión visual pendiente. |
| 07 Impresión | Ya existente y reforzada | Constancia provisional diferenciada del DTE. La constancia de una operación cerrada sin DTE no está disponible. Las impresiones históricas de ventas anuladas conservan su indicación de anulación. |
| 08 Concurrencia | Implementada sobre el bloqueo existente | Certificación, consulta, reintento y cierre comparten el bloqueo de sesión por intención. Se revalida la fila antes de persistir. La recuperación de UUID toma además un bloqueo transaccional por tenant, ambiente y autorización. |
| 09 Scheduler | Parcial | Lotes de 10 por defecto, máximo 20, orden intercalado por negocio y aislamiento de errores. Backoff técnico de 5, 10, 20, 40, 80 y 120 minutos. El monitor existente sigue proporcionando alertas de intenciones abiertas. El heartbeat se verifica con la salida supervisada del cron. |
| 10 Anulación comercial interna | Parcial | Super Admin, una venta POS provisional y un cobro íntegro en efectivo desde la caja original abierta. Se bloquean crédito, pagos combinados, otra caja, reservas de crédito, rutas, devoluciones, cotizaciones y evidencia fiscal positiva. |
| 11 Estado histórico | Implementada | `cancelled_no_dte` queda fuera del scheduler. La migración protege el estado y la resolución administrativa existente sin actualizar registros. Una revisión tardía validada solo registra una incidencia fiscal. |
| 12 Observabilidad | Implementada localmente | La primera incidencia de transporte queda separada de resultados posteriores. Las fechas conservan su fuente. No se modifican los timeouts ni se atribuye el incidente al formato de fecha. |

## Contrato de cierre y recuperación

El cierre sin DTE requiere verificación reciente en el portal de Digifact, una consulta original compatible, reporte diario fresco cuyo total informado coincida con las filas recibidas, motivo, confirmación de efectivo devuelto y confirmación de devolución física. La evidencia administrativa queda disponible si falla la transacción comercial. La ausencia sigue siendo una observación al momento de consultar. Un DTE que aparezca después requiere intervención fiscal.

La reversión reutiliza `SaleStockCancellationService`, `CashRegister`, `CashRegisterClosingCorrections` y la cancelación del control manual existente. Restaura inventario, registra el efecto de caja y cierra venta e intención en la misma transacción. Los vínculos de cartera y reservas quedan fuera de esta modalidad. El cierre y los reintentos comprueban la resolución persistida. Responder por UUID nunca reejecuta ventas, pagos ni movimientos. Las transacciones comerciales se abren después de las consultas de solo lectura al proveedor. Se conserva el comportamiento de R1/R2 para anulaciones de DTE.

El valor `ESTATUS` vacío del reporte diario junto a un acuse de recepción permite localizar el DTE. Si faltan confirmación de vigencia y acuse de anulación explícito, el caso sigue en revisión. `GetDocument` y la fila diaria aportan evidencia en conjunto y nunca habilitan una nueva emisión. La recuperación histórica también requiere que exista un payload fiscal original suficiente.

Los valores predeterminados vigentes son 5 s de conexión, 10 s para token y consulta, 20 s para certificación y descarga de XML, y 15 s para HTML. Las consultas autenticadas pueden renovar el token después de 401. El POST de certificación conserva su regla de envío único por intento durable. Los valores efectivos del entorno se deben verificar al desplegar.

## Archivos y puntos de entrada

- `DigifactClient.php` conserva la autenticación, añade el reporte diario y limita los datos en logs y la clasificación de errores internos. `DigifactReconciliationService.php` clasifica respuestas y valida la evidencia congelada. `DigifactInvoiceService.php` y `FelCertifiedXmlParser.php` preservan identificadores, XML y fechas del proveedor.
- `FiscalDocumentIntentService.php` coordina recuperación, bloqueos y transiciones. `ProvisionalCashSaleCancellation.php` acota la reversión comercial a ventas provisionales simples. `FiscalDocumentIntent.php` y la migración definen y protegen el cierre terminal.
- `SuperAdmin/FelIncidentController.php`, `routes/web.php` y `SuperAdmin/FelIncidents/Index.tsx` amplían la conciliación existente y añaden el cierre bajo `super.admin`. `FiscalDocumentIntentController.php` bloquea la constancia de una venta cerrada. `routes/console.php` procesa el lote programado. Se reutiliza el permiso global de Super Admin.
- `DigifactInternalReferenceContractTest.php`, `FiscalDocumentIntentDurabilityTest.php`, `CriticalPosFelFlowTest.php` y `RouteFelCommercialCorrectionTest.php` cubren el contrato local y adaptan las respuestas simuladas al nuevo requisito de identidad. `DigifactRecoveryEvidence.php` centraliza los datos sintéticos.

## Validación manual en Windows

Ejecutar únicamente con PostgreSQL aislado de pruebas y proveedores simulados. Estos comandos se entregan para el operador.

```powershell
Set-Location C:\laragon\www\blunk
php artisan test tests/Feature/DigifactInternalReferenceContractTest.php --stop-on-failure
php artisan test tests/Feature/FiscalDocumentIntentDurabilityTest.php --filter 'independent_provider_lock|recovery_after_response_persistence_failure|repeated_negative|reconciliation_never|certification_http_401|late_route_certification' --stop-on-failure
php artisan test tests/Feature/CriticalPosFelFlowTest.php --filter 'provisional_receipt|closes_a_provisional_cash_sale|super_admin.*reconciliation|reconciliation.*|explicit_provider_rejection|internal_5024_on_certification' --stop-on-failure
php artisan test tests/Feature/RouteFelCommercialCorrectionTest.php --stop-on-failure
php artisan test tests/Feature/DigifactCancellationContractTest.php --stop-on-failure
php artisan test tests/Feature/FelCancellationRecoveryConcurrencyTest.php --stop-on-failure
npm.cmd exec -- tsc --noEmit
npm.cmd run build
git diff --check
```

```powershell
$phpFiles = @(
  'app/Http/Controllers/FiscalDocumentIntentController.php',
  'app/Http/Controllers/SuperAdmin/FelIncidentController.php',
  'app/Models/FiscalDocumentIntent.php',
  'app/Services/Fel/FelCertifiedXmlParser.php',
  'app/Services/Fel/Providers/Digifact/DigifactClient.php',
  'app/Services/Fel/Providers/Digifact/DigifactInvoiceService.php',
  'app/Services/Fel/Providers/Digifact/DigifactReconciliationService.php',
  'app/Services/Fiscal/FiscalDocumentIntentService.php',
  'app/Services/Fiscal/ProvisionalCashSaleCancellation.php',
  'database/migrations/2026_12_14_000001_protect_administratively_closed_fiscal_intents.php',
  'routes/console.php', 'routes/web.php',
  'tests/Feature/CriticalPosFelFlowTest.php',
  'tests/Feature/DigifactInternalReferenceContractTest.php',
  'tests/Feature/FiscalDocumentIntentDurabilityTest.php',
  'tests/Feature/RouteFelCommercialCorrectionTest.php',
  'tests/Support/DigifactRecoveryEvidence.php'
)
foreach ($file in $phpFiles) { php -l $file; if ($LASTEXITCODE) { break } }
php artisan migrate:status --env=testing
php artisan migrate --pretend --env=testing
```

## Activación posterior en Ubuntu y CloudPanel

Tras aprobar pruebas y revisar el SQL, aplicar la migración según el procedimiento de despliegue existente. Identificar el usuario del sitio, el directorio de la versión activa y el binario PHP de ese sitio. Bajo ese usuario, ejecutar `php artisan schedule:list` antes de instalar el cron. Sustituir la entrada dedicada a `system:monitor` por una sola entrada de Scheduler. La lista debe incluir tanto `system:monitor` como `fel:reconcile-unknown-intents` cada cinco minutos.

```cron
* * * * * cd /ruta/de/la/version/activa && /ruta/al/php artisan schedule:run >> /ruta/logs/blunk-scheduler.log 2>&1
```

Configurar rotación y supervisión del log para detectar ausencia de ejecuciones y fallos repetidos. Verificar identidad efectiva y permisos del cron con `sudo -u USUARIO_DEL_SITIO crontab -l` y `sudo -u USUARIO_DEL_SITIO /ruta/al/php /ruta/de/la/version/activa/artisan schedule:list`. Confirmar dos ciclos y revisar el monitor de incidencias. La programación habilita consultas reales de recuperación de intenciones vencidas cuando el cron ya está activo. Programar esa activación de forma coordinada.

Verificar en solo lectura el incidente histórico: venta anulada, intención `cancelled_no_dte`, `next_reconciliation_at` nulo y evidencia original intacta. Confirmar una sola salida compensatoria en la caja histórica, el saldo esperado y la constancia inaccesible como operación vigente. Revisar visualmente móvil, impresiones, errores, permisos y recuperación con datos controlados antes de operar sobre nuevos casos.
