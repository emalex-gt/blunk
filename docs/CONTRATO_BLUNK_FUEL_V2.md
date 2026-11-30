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

Pendientes de este contrato: búsqueda e identidad fiscal de clientes, vinculación de terminales, preparación comercial, efectivo, certificación fiscal y proveedores de pago.
