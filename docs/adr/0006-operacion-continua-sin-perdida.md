# ADR 0006 — Operación continua y cero pérdida (offline y en línea)

Estado: aceptado (decisión del dueño del producto, 2026-12-11).

## Contexto
Los gestores cobran y desembolsan en campo, a menudo sin señal. El dueño del producto exige:
- Ningún pago, desembolso, visita u operación capturada puede perderse.
- La app no borra nada local hasta asegurarse de que la web lo registró, y viceversa.
- Nada en el sistema detiene la operación del gestor para cobrar o desembolsar (siguiendo el proceso de crédito). Todo queda registrado.

## Decisión

### 1. Entrega garantizada en ambos sentidos (acuse de dos fases)
- **Dispositivo → servidor.**
  - Toda operación capturada recibe en el dispositivo un `uuid_cliente` (UUIDv7) y se guarda en su bandeja de salida local cifrada antes de mostrarse como "registrada localmente".
  - El servidor la recibe de forma idempotente por `(empresa, dispositivo, uuid_cliente)` y la persiste en `operaciones_offline` **antes** de cualquier validación de negocio.
  - El servidor responde con un acuse que incluye el id del servidor y el estado.
  - El dispositivo solo marca la operación como sincronizada (y solo entonces puede depurarla, tras una retención configurable) al recibir ese acuse.
  - Si el acuse se pierde, el reenvío devuelve el mismo resultado.
- **Servidor → dispositivo.**
  - Los paquetes (catálogos, cartera, ruta, cobros del día) son versionados e incrementales.
  - El servidor no da por entregado un cambio hasta recibir el acuse del dispositivo con la versión aplicada.
  - Las revocaciones (cliente retirado de la cartera, cambio de cuenta de depósito) se reenvían hasta tener acuse.
- Nunca se borra en un lado lo que el otro no ha confirmado.

### 2. Recibir siempre, validar después, nunca descartar
Una operación recibida **nunca se rechaza ni se pierde** por reglas de negocio. Se aplica, o se aplica con observación, o queda en revisión con alerta al supervisor. Estados de `operaciones_offline`:

`recibida → aplicada | aplicada_con_observacion | en_revision → (resuelta)`

Casos y tratamiento:

| Caso | Tratamiento |
|---|---|
| Caja cerrada | El cobro entra a la siguiente sesión del gestor o a la partida "efectivo por aplicar" de su caja, con alerta |
| Crédito ya liquidado o monto mayor al saldo | El excedente va a saldo a favor, con alerta |
| Crédito reestructurado mientras tanto | Se aplica a la versión vigente, con observación |
| Duplicado | Se responde el resultado original (idempotencia) |

La validación de **seguridad** sí rechaza: dispositivo revocado, firma o token inválidos, otra empresa. Aun así queda registro auditado de lo recibido.

### 3. Sin bloqueos que detengan la cobranza o el desembolso en curso
- Las reglas operativas generan **alertas y pendientes**, no paros. Esto aplica a límites de efectivo, caja pendiente de entrega, jornada no cerrada, diferencias de arqueo, geocerca y cobertura.
- El ciclo estricto de caja (apertura/cierre) se mantiene para la custodia del efectivo. Si un gestor tiene su caja pendiente de entrega o sin cerrar, **puede seguir cobrando**: lo cobrado se registra en una sesión de continuidad o en "efectivo por aplicar", ligada a su caja, y el supervisor recibe la alerta. El dinero nunca queda sin registro.
- Los controles del **proceso de crédito** se mantienen: originación, autorización, personas bloqueadas para *nuevos* créditos y renovaciones, y desembolso de un crédito no aprobado. No son bloqueos operativos: son el proceso. Un crédito aprobado y listo para desembolso no se detiene por reglas operativas.
- Los bloqueos técnicos de base de datos (locks) se limitan a transacciones cortas: nada de llamadas a proveedores externos dentro de una transacción que bloquee filas de crédito o caja.

### 4. Registro de todo
Todo intento, aplicación, observación, revisión y resolución queda en `operaciones_offline`, auditoría y outbox. Nada se sobrescribe; las correcciones son reversos o compensaciones.

## Consecuencias
- Caja: modo "continuidad" (sesión o partida de efectivo por aplicar) para cobros que llegan con la caja cerrada o pendiente de entrega.
- Créditos y Pagos: aplicar pagos de campo nunca rechaza por estado; maneja excedentes, liquidados y versiones.
- Sincronización móvil: protocolo de acuse de dos fases, reintentos, retención local configurable, panel de operaciones en revisión.
- Pruebas obligatorias:
  - Pérdida de acuse con reenvío.
  - Reenvío múltiple.
  - Desorden de llegada.
  - Caja cerrada.
  - Crédito liquidado.
  - Caída a media sincronización.
  - Ninguna operación perdida tras N reintentos.
