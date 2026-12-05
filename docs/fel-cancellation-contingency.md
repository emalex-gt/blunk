# Anulación interna de contingencia FEL

La reversión comercial deja la venta anulada en Blunk y conserva el estado fiscal del DTE. La fecha, el operador, la sucursal histórica, el motivo y la procedencia se guardan en la solicitud fiscal. La marca y la incidencia urgente se registran en la misma transacción que caja, existencias, cartera, reservas y control de facturación manual. La corrección contable de caja no acredita una devolución material de dinero.

`confirmed_at` registra la confirmación fiscal. `finalized_at` sigue indicando finalización completa. Una confirmación posterior sobre una contingencia registrada solo cambia los estados fiscales y cierra la incidencia. Las solicitudes históricas con `finalized_at` conservan la reparación fiscal de R1. Una venta anulada sin marca comercial ni finalización histórica exige revisión.

La incidencia se abre al registrar un rechazo o un resultado incierto. La contingencia eleva la misma incidencia a P0. La revisión administrativa y la evidencia documental de imposibilidad fiscal conservan visible la incidencia. El cierre exige los dos componentes completos. R1 conserva sus reglas para reenvío, conciliación y evidencia privada.

El resultado del proveedor y su evento se guardan antes del registro de incidencias. Si falla el registro, el monitor o la acción de recuperación en Super Admin lo repiten bajo bloqueo de la solicitud, sin enviar una petición fiscal. Las contingencias pendientes aparecen como P0, y los rechazos, resultados inciertos y cierres locales ordinarios como P1. La evidencia de imposibilidad fiscal bloquea el reintento directo. Para reconsiderarlo se requiere una aclaración posterior de Digifact, vinculada al evento de imposibilidad y respaldada por otro documento.

El reporte de ventas y sus exportaciones Excel y PDF son comerciales y comparten la etiqueta de estado. En el alcance revisado, Blunk no tiene un informe fiscal independiente que filtre DTE por el estado comercial de la venta. La impresión FEL sigue disponible mientras el documento permanezca certificado o anulado fiscalmente.

## Despliegue

1. Aplicar la migración aditiva `2026_12_04_000002_add_fel_cancellation_contingency`. Registra el permiso, protege la marca comercial y crea una incidencia por solicitud histórica pendiente que ya estaba rechazada o incierta. El registro histórico es idempotente y carece de efectos comerciales o fiscales.
2. Desplegar la aplicación y sus recursos compilados con la contingencia desactivada. Validar las anulaciones normales y las incidencias existentes.
3. En Super Admin, habilitar la opción FEL solo para los negocios que la necesiten. Asignar explícitamente `sales.cancel_fel_contingency` además de `sales.cancel` a los operadores autorizados. El catálogo no concede automáticamente el permiso por ser owner o Super Admin.
4. Probar con ventas ficticias. Usar un caso de crédito con reserva decimal y descuento, y otro de efectivo con caja abierta. Verificar la modal en móvil, el estado del comprobante y el reporte de ventas, la incidencia P0 y el cierre posterior mediante evidencia sintética.

## Retirada operativa

Desactivar la configuración por tenant para detener nuevas contingencias. Mantener el código de recuperación y la migración mientras existan marcas o incidencias vinculadas. El rollback de la migración está bloqueado cuando eliminaría esos registros. Una incidencia ya abierta se puede conciliar con la configuración desactivada. No volver a una versión del código que desconozca la marca si quedan contingencias abiertas.
