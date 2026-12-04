# Apertura del inventario de control

Registra un saldo validado por producto y sucursal. Usa el ID interno de Blunk para identificar cada producto. El responsable debe tener acceso a la sucursal y el permiso `manual_billing.open`. Incluye en el motivo la fuente del saldo y la justificación del corte. El módulo de control manual debe estar activo para guardar aperturas.

Desde Inventario de control, **Registrar apertura** usa el instante del servidor. La existencia física se muestra como referencia. Escribe la cantidad inicial de control, incluso si es cero.

Las compras, anulaciones, traslados, confirmaciones manuales y compensaciones no comparten un bloqueo general de corte con la apertura. Pausa esas operaciones para el producto y la sucursal, deja que terminen las transacciones en curso y espera a que transcurra al menos un segundo completo desde la última operación. Valida el saldo de control, registra la apertura y confirma que aparece en el listado antes de reanudar. El límite se almacena con precisión de segundos.

El corte ISO 8601 debe incluir la zona horaria. El saldo de apertura representa el saldo **inmediatamente anterior** al instante indicado. Los movimientos con fecha **igual o posterior** se aplican al saldo. Si la fuente ya incluye operaciones registradas en el instante elegido, ajusta el corte y el saldo juntos para evitar contarlas dos veces. En ventas se usa la fecha de confirmación manual. Una compensación de control usa su propia fecha de registro, incluso si el ajuste original es anterior al corte.

El CSV usa UTF-8, separador coma y cabecera `product_id,quantity`. Cada ID debe aparecer una sola vez. Las cantidades admiten signo negativo, punto decimal y hasta cuatro decimales. Cada archivo corresponde a una sucursal y un corte.

```text
php artisan manual-billing:open-inventory ID_SUCURSAL --csv=ARCHIVO.csv --cutoff=FECHA_ISO8601 --actor=ID_USUARIO --reason="Fuente y justificación" --dry-run
```

La simulación valida todos los registros sin escribir. Para aplicar el archivo validado, retira `--dry-run`. Se guardan todas las aperturas nuevas en una transacción. Repetir exactamente la cantidad, el corte, el responsable y el motivo conserva la apertura existente. Una diferencia rechaza el archivo completo.

La apertura individual sigue disponible.

```text
php artisan manual-billing:open-inventory --actor=ID_USUARIO --reason="Fuente y justificación" -- ID_SUCURSAL ID_PRODUCTO CANTIDAD FECHA_ISO8601
```
