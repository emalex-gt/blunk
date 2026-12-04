# Contrato de Blunk Fuel API V2

La API conserva el prefijo `/api/fuel/v1` y el campo `api_version: "fuel/v1"`. V2 identifica la ampliación funcional. Los clientes existentes pueden continuar registrando consumos con `pump_number` y sin identificadores de equipo. Laravel calcula importes, valida permisos y conserva el historial.

## Autenticación y cabeceras

- `POST /api/fuel/v1/auth/token` recibe `email`, `password` y `device_name`. Devuelve `token_type`, `access_token`, `expires_at` en ISO 8601, `default_branch_id` y `abilities`. Vigencia de 12 horas. HTTPS obligatorio fuera de desarrollo y pruebas.
- En las solicitudes de captura y consulta enviar `Authorization: Bearer <access_token>`, `Accept: application/json` y `X-Blunk-Branch: <id>`. Enviar `Content-Type: application/json` para cuerpos JSON. Laravel comprueba empresa, sucursal y permisos vigentes aunque el token conserve una ability anterior.
- `POST /api/fuel/v1/auth/logout` revoca el token Fuel usado en la solicitud. Devuelve `{"revoked":true}`.
- El acceso de lectura requiere `fuel:read` y `fuel.view`. La captura manual exige `fuel:manual` y `fuel.record_manual`. La captura automática exige `fuel:automatic`, `fuel.record_automatic` y `fuel:device:{device_id}`. El login de operador emite permisos de lectura y, cuando procede, captura manual. La integración física del surtidor es responsabilidad de un adaptador confiable.

## Estación y equipo

| Método y ruta bajo `/api/fuel/v1` | Respuesta |
| --- | --- |
| `GET /bootstrap` | Contexto de empresa, operador y sucursales, catálogo Fuel, métodos de pago informativos y capacidades vigentes. |
| `GET /pumps` | Surtidores activos de la sucursal, mangueras activas con combustible disponible, capacidades y cantidad de consumos pendientes. |
| `GET /pumps/{pump}/dispenses` | Consumos asociados a ese surtidor en la sucursal. Acepta `status=pending`, `limit` y `before_id`. |
| `GET /dispenses` | Consumos de la sucursal, incluidos los históricos sin equipo vinculado. Acepta `limit` y `before_id`. |

En `bootstrap`, `configured_pumps` indica si hay algún surtidor activo. `manual_consumption` y `automatic_consumption` combinan abilities y permisos actuales del operador. `payments`, `invoicing`, `inventory_deduction` y `neonet` están en `false`. El catálogo usa el precio Blunk de la sucursal o el precio comercial de respaldo. `fuel_product_id` identifica una configuración Fuel y `product_id` identifica el producto comercial.

Ejemplo de `GET /pumps`

```json
{
  "data": [
    {
      "id": 13,
      "number": 2,
      "name": "Isla 2",
      "status": "active",
      "capabilities": {"manual": true, "automatic": false},
      "pending_dispenses_count": 1,
      "nozzles": [
        {"id": 52, "number": 1, "fuel_product_id": 6, "label": "Regular", "price_per_liter": "31.50", "unit": "L"}
      ]
    }
  ]
}
```

Las capacidades por surtidor se condicionan además a las modalidades habilitadas en ese equipo. El contador y `status=pending` requieren simultáneamente `status=recorded`, `payment_status=unpaid` e `invoice_status=not_requested`. Las listas de consumos se ordenan por ID descendente. `limit` admite 1 a 100 y por defecto es 30. Si `pagination.has_more` es verdadero, enviar `pagination.next_before_id` como siguiente `before_id`.

La administración web en `/fuel/pumps` requiere `fuel.manage_pumps` asignado explícitamente. La pantalla usa la sucursal activa. Los números de surtidor son únicos por empresa y sucursal. Los números de manguera son únicos por surtidor. Desactivar equipo preserva los consumos existentes. El mantenimiento de una configuración de combustible y de su precio se realiza en Blunk.

## Registro y recuperación

`POST /api/fuel/v1/dispenses/manual`

```json
{
  "request_key": "3fc29fb8-6398-42b8-bcab-e2da0219c308",
  "fuel_product_id": 6,
  "pump_number": 2,
  "pump_id": 13,
  "nozzle_id": 52,
  "entry_mode": "liters",
  "value": "10.000",
  "expected_price_per_liter": "31.50"
}
```

`pump_id` y `nozzle_id` son enteros opcionales que se envían juntos. El surtidor debe admitir la modalidad y la manguera activa debe usar la configuración seleccionada. Android v1 puede omitir ambos. El precio esperado sólo comprueba que la tarifa siga vigente. La cantidad se envía como decimal de hasta tres posiciones para litros o dos para el modo `amount`. El servidor calcula litros, tarifa e importe y responde con strings decimales.

`POST /api/fuel/v1/dispenses/automatic` usa los mismos campos operativos y reemplaza `request_key` por `device_id` y `external_event_id`. Acepta `occurred_at` opcional en ISO 8601.

Ejemplo de respuesta del registro manual nuevo

```json
{
  "data": {
    "id": 1802,
    "pump_id": 13,
    "nozzle_id": 52,
    "fuel_product_id": 6,
    "product_id": 312,
    "fuel": "Regular",
    "pump_number": 2,
    "liters": "10.000",
    "price_per_liter": "31.50",
    "total": "315.00",
    "currency": "GTQ",
    "entry_mode": "liters",
    "source": "manual",
    "status": "recorded",
    "payment_status": "unpaid",
    "invoice_status": "not_requested",
    "created_at": "2026-11-30T16:00:00+00:00",
    "occurred_at": null
  },
  "idempotent_replay": false
}
```

El registro devuelve **201** al crear. Ante un timeout, reenviar el mismo cuerpo y UUID o el mismo dispositivo e ID de evento. Un replay idéntico devuelve **200** con el mismo ID e `idempotent_replay: true`, incluso tras un cambio de configuración. Una clave reutilizada con datos distintos devuelve **409**. La unicidad es por empresa, sucursal y origen. Las respuestas de consumos legacy contienen `pump_id: null` y `nozzle_id: null`.

## Clientes e identidad fiscal

Los clientes se comparten dentro de la empresa. Ambas rutas comprueban la sucursal del operador, `fuel:read`, `fuel.view`, el permiso `customers.view` y el módulo Clientes. La validación fiscal requiere además `customers.create` y el módulo FEL Guatemala. `bootstrap.capabilities.customer_search` y `customer_tax_lookup` indican si el operador puede usar cada ruta. La segunda capacidad no garantiza que el proveedor externo responda.

`GET /api/fuel/v1/customers/search?q=Cliente&limit=10&after_id=40` busca por nombre, nombre comercial, contacto y documento. Acepta NIT y CUI con separadores, y teléfono en coincidencia exacta. La búsqueda requiere un término de 3 a 80 caracteres. El límite es de 1 a 25 y por defecto es 10. Usar `pagination.next_after_id` para avanzar por ID ascendente. Los clientes fusionados o sin nombre quedan fuera de la selección. Sólo se exponen los datos necesarios para identificar un resultado.

```json
{
  "data": [{"id": 41, "name": "Cliente de ejemplo", "doc_type": "NIT", "document_hint": "••••9085", "tax_verified": true}],
  "pagination": {"has_more": false, "next_after_id": null}
}
```

`POST /api/fuel/v1/customers/tax-lookup` recibe un documento `NIT` o `CUI`. Laravel reutiliza una identidad verificada exacta del tenant, la caché fiscal vigente o Digifact. Si corresponde, crea o actualiza el cliente mediante la identidad fiscal única. El cliente Android debe seleccionar por `data.id`. Un nombre enviado con la petición carece de efecto sobre el nombre fiscal.

```json
{"doc_type": "NIT", "doc_number": "5728908-5"}
```

```json
{"data": {"id": 41, "name": "Cliente de ejemplo", "doc_type": "NIT", "tax_verified": true, "doc_number": "57289085"}}
```

Para Consumidor Final enviar `{"doc_type":"CF","dispense_id":1802}`. La selección usa el consumo de la sucursal y el límite de factura CF del POS. A partir de Q 2,500.00 se exige una identidad fiscal válida. CF devuelve el ID del cliente genérico canónico y `tax_verified: false`. Esta selección no autoriza emitir una factura ni realizar una venta. La operación comercial deberá validar de nuevo su elegibilidad.

| Respuesta de consulta fiscal | Significado |
| --- | --- |
| 200 | Cliente seleccionado, creado o verificado. El mismo documento y tipo devuelve el mismo cliente del tenant. |
| 404 `identity_not_found` | El proveedor devolvió una consulta válida sin datos. |
| 422 con `errors` | Documento inválido, identidad inactiva o selección CF no permitida. CF sobre el límite usa `final_consumer_not_allowed`. |
| 503 `lookup_unavailable` | Proveedor sin configurar, inaccesible o con respuesta inválida. Puede reintentarse. |
| 504 `lookup_timeout` | La consulta agotó su tiempo de espera. Puede reintentarse. |

Para verificar un NIT nuevo o todavía no verificado, Laravel exige que Digifact devuelva el NIT solicitado y su nombre en un único registro. Si la caché contiene evidencia insuficiente o inconsistente, Laravel vuelve a consultar. Una respuesta ambigua del proveedor devuelve **503** con `lookup_unavailable`. [Referencia de consulta NIT de Digifact](https://documentacion.digifact.com/gt/api).

La consulta fiscal es síncrona. Ante un fallo transitorio Android debe mantener la selección pendiente de validación y evitar tratar un nombre local como verificado. No se devuelven direcciones, teléfonos, credenciales ni datos crudos de Digifact.

## Terminales Android

Un terminal vinculado identifica el equipo y sus surtidores autorizados. La identidad del operador sigue viniendo de su token Bearer. La ingestión automática conserva su token de dispositivo y su alcance `fuel:device:{device_id}`. Las rutas de captura v1 siguen disponibles con sus credenciales anteriores.

En Blunk web, `/fuel/terminals` requiere asignación explícita de `fuel.manage_terminals`. El administrador puede crear un terminal, indicar nombre y sucursal, asignar surtidores, consultar su estado, generar un código y revocar su acceso. Cambiar de sucursal revoca la credencial y obliga a asignar los surtidores de la sucursal nueva. Generar un código invalida inmediatamente la credencial y el código anteriores. Los códigos tienen 12 caracteres hexadecimales, vencen a los cinco minutos y se consumen una sola vez.

En las tres rutas móviles, enviar Bearer, `X-Blunk-Branch` y `Accept: application/json`. Se exige HTTPS fuera de desarrollo y pruebas. `bootstrap.capabilities.terminal_pairing` señala que la vinculación está disponible para ese contexto y transporte.

| Ruta bajo `/api/fuel/v1` | Entrada y resultado |
| --- | --- |
| `POST /terminals/pair` | JSON con `code`. Devuelve el terminal y su credencial de 30 días. |
| `POST /terminals/refresh` | Cabecera `X-Blunk-Terminal` con credencial vigente, cuerpo vacío. Rota la credencial y devuelve la nueva. |
| `GET /terminals/current` | Cabecera `X-Blunk-Terminal`. Devuelve el terminal y sus surtidores actualmente activos. |

Ejemplo de vinculación

```json
{"code": "12AB34CD56EF"}
```

```json
{
  "data": {
    "terminal": {
      "id": 7,
      "name": "Caja Central",
      "branch_id": 4,
      "pump_ids": [13],
      "credential_expires_at": "2026-12-30T16:00:00+00:00"
    },
    "credential": "<valor opaco de 64 caracteres>"
  }
}
```

`current` devuelve directamente el objeto de terminal bajo `data`, sin credencial. Guardar la credencial únicamente en el almacenamiento protegido de Android. La respuesta a `pair` o `refresh` es la única ocasión en que se entrega. Al recibir una credencial nueva, sustituir la anterior. Si se pierde esa respuesta y la anterior ya no es válida, pedir un código nuevo al administrador. Laravel almacena resúmenes de los códigos y las credenciales.

Un código inválido, vencido, ya usado o de otra empresa o sucursal devuelve **422** sin distinguir esas condiciones. Una credencial incorrecta, revocada, expirada o fuera del ámbito devuelve **403**. Repetir una consulta `current` es seguro. Las vinculaciones admiten hasta cinco intentos por minuto y las rotaciones hasta quince, además del límite general de Fuel autenticado.

## Errores y límites

| Código | Tratamiento |
| --- | --- |
| 401 | Volver a autenticar al operador. |
| 403 | Verificar permisos y alcance vigentes, incluida la sucursal. |
| 404 | El surtidor solicitado no está en la sucursal del contexto. |
| 409 | Recuperar el contexto de la operación sin reenviar datos diferentes con la misma clave. |
| 422 | Revisar `errors`, el equipo, el catálogo o el precio antes de confirmar cualquier cambio. |
| 429 | Esperar antes de reintentar. |

La captura guarda únicamente consumos. Conserva independientes los estados operativo, de pago y fiscal. No genera ventas, pagos, movimientos de caja o inventario ni documentos fiscales. Los métodos de pago presentes en `bootstrap` describen el catálogo comercial y no habilitan cobros.

Pendientes de este contrato: preparación comercial, efectivo, certificación fiscal y proveedores de pago.
