# Recuperación de certificación FEL

Las nuevas intenciones nacen en `pending` con autorización para su primer envío. Antes del POST, PostgreSQL guarda la referencia del proveedor, la fecha de emisión, el emisor, el ambiente y la huella del payload. En esa misma transacción se consume la autorización y la intención queda en `unknown`. Un bloqueo de sesión coordina envío y consulta sin mantener una transacción abierta durante el acceso a Digifact.

El comando `fel:reconcile-unknown-intents` y la consulta desde Super Admin usan `SHARED_GETDTEINFO_BY_INTERNALID` con la referencia y fecha originales. Un DTE verificado se finaliza localmente con la intención original, incluso si se perdió la respuesta del POST. Las intenciones históricas `pending` sin constancia de envío y `retryable` se consultan bajo las mismas reglas.

Una consulta vacía informa lo observable en ese momento. Tras tres consultas negativas se detiene la consulta programada y queda disponible la consulta manual. La antigua ruta de reintento y el proceso programado únicamente concilian. Un rechazo explícito queda registrado y preserva su respuesta.

## Reintento manual de una venta provisional

En Incidencias FEL, un Super Admin activo puede solicitar **Reintentar certificación** para una venta provisional aceptada y completada, con intención `unknown` y envío original acreditado. La acción exige motivo y confirmación. La garantía de trabajo aprobada es la protección de la referencia interna por Digifact mediante `VALIDAR`. El reenvío conserva exactamente el payload congelado y la referencia, incluida la adenda `BLUNK-INTENT-{uuid}`.

La acción consulta primero la referencia original. Si encuentra un DTE verificado, lo vincula a la misma venta. Solo `confirmed_absence` en esa consulta permite continuar. Los fallos técnicos, resultados ambiguos, contradicciones, autorizaciones existentes y cierres bloquean el envío. El plazo es inferior a 120 horas desde `Header.IssuedDateTime`, interpretado en Guatemala si falta el offset. Se verifica de nuevo inmediatamente antes del POST. La consulta del DTE y la finalización local siguen disponibles después del vencimiento.

La exclusión de sesión PostgreSQL `fel-certification:{id}` cubre consulta, reserva y envío. Cada autorización se consume una sola vez. `last_reconciliation_result.manual_retries` conserva el operador, motivo, fecha, referencia, huella, consulta y resultado. El payload se conserva en `fiscal_payload`, protegido por el disparo original y su huella. Una interrupción puede dejar el intento en `dispatched`. El sistema nunca reenvía automáticamente.

Una respuesta de duplicidad reconocible motiva solamente una consulta. La respuesta positiva con XML requiere verificar identidad y total. Una autorización sin XML suficiente requiere confirmación por consulta. Un rechazo explícito del reintento bloquea otros envíos y deja disponible la conciliación original. La finalización usa la venta existente y conserva sus movimientos.
