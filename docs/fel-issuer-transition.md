# Transición de identidad fiscal FEL

1. Aplicar primero la migración aditiva. Las razones sociales quedan sin valor inicial. Los nombres comerciales existentes no acreditan una razón social.
2. Antes de habilitar nuevas certificaciones, el operador autorizado debe completar **Razón social del emisor** en Super Admin para cada tenant FEL, contrastándola con su documentación fiscal. Verificar por separado el NIT y los datos fiscales de cada sucursal.
3. En Ferrymas, contrastar el NIT 116806982 y trasladar al campo fiscal la razón social ya corregida en producción, **CORPORACIÓN FERRYMAS, SOCIEDAD ANÓNIMA**. La migración no realiza ese traslado ni cambia la configuración de otros tenants.
4. Verificar una venta simulada con el nombre fiscal y establecimiento esperados. La validación del nombre se aplica al construir un payload nuevo. Las solicitudes ya persistidas conservan su payload y sus controles de recuperación. Los cambios de NIT, ambiente o proveedor continúan sujetos al contrato de reconciliación.

La impresión prioriza la fotografía inmutable del documento y su procedencia. Para históricos, utiliza el XML conciliado, el payload y los metadatos conservados. Un XML ausente admite un payload histórico con emisor y receptor. Un XML inválido o contradictorio requiere revisión y bloquea la impresión y el PDF internos. La descarga fiscal autorizada conserva su flujo existente. Una discrepancia no cambia la certificación confirmada ni autoriza otro envío.

El diagnóstico distingue datos proporcionados, ausentes y explícitamente vacíos. La razón social es obligatoria para nuevas certificaciones. Emisor, receptor y autorización históricos son necesarios para imprimir con QR. La anulación exige además la fecha de emisión original y autenticación compatible con el emisor. Los datos de presentación opcionales se muestran solo si existe evidencia histórica.

## Reconciliación de un DTE

1. Aplicar también `2026_12_08_235901_create_fel_fiscal_identity_evidence.php`. Verificar los identificadores internos del tenant y DTE, el proveedor y el ambiente originales.
2. Desde una consola restringida, un operador autorizado puede invocar `app(\App\Services\Fel\FelFiscalIdentityReconciler::class)->reconcileFromProvider($businessId, $documentId, $operator)`, pasando el usuario activo de Super Admin que realiza la revisión. El servicio consulta el XML bajo la autorización original y contrasta su identidad con la solicitud original disponible y las credenciales del tenant.
3. La evidencia complementaria conserva el XML, la huella, la procedencia, el operador y la fecha. Repetir la consulta con el mismo XML reutiliza el registro. PostgreSQL protege la fotografía original y la evidencia complementaria. Los XML discrepantes o ilegibles de certificación quedan reservados a revisión interna.
4. Si el proveedor no devuelve evidencia conciliable o la autenticación no coincide, conservar el caso en revisión. La consulta del XML no acredita el estado de una anulación. Continuar esa recuperación mediante su procedimiento fiscal específico.

La primera evidencia válida por campo conserva su valor y procedencia. Una consulta posterior puede completar un campo ausente o verificar un valor que solo constaba en el payload. Si contradice un campo conciliado, se rechaza la incorporación y se registra el identificador de documento, el operador, la huella y los campos en conflicto para la revisión.

La fecha de emisión se compara con el XML por instante. Cuando falta un offset, se interpreta en `America/Guatemala`. La fecha de certificación se conserva por separado. Una contradicción bloquea la impresión interna y el envío de anulaciones hasta su conciliación. Una solicitud persistida conserva su fecha de envío original, y una confirmación fiscal existente conserva el procedimiento ordinario de finalización local.
