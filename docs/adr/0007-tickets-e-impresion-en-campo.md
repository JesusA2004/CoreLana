# ADR 0007 — Tickets de pago e impresión en campo (Bluetooth)

Estado: aceptado como diseño; se implementa en Pagos (recibos) y Sincronización móvil.

## Problema
El gestor cobra en campo, muchas veces sin señal, y entrega al cliente un ticket impreso en una impresora térmica Bluetooth. El ticket muestra:
- Marca de la empresa.
- Saldo antes del pago, monto recibido y saldo después del pago.
- Un fondo o imagen configurable.

¿Dónde vive la regla de negocio?

## Decisión: el backend es la autoridad; la app solo dibuja e imprime

| Qué | Dónde | Cómo |
|---|---|---|
| Diseño del ticket (campos, orden, textos legales, logotipo, fondo, ancho 58/80 mm) | Backend | `plantillas_ticket` versionadas por empresa (y opcionalmente por sucursal), con vista previa en la web |
| Recursos de marca (logo, fondo) | Backend → paquete offline | Se convierten en el servidor a mapa de bits monocromo del ancho del papel (dithering) |
| Datos por cuenta: saldo antes, cuota exigible, número de contrato, cliente, referencias | Backend → paquete offline | Se descargan antes de salir a ruta, con la fecha y hora de corte del dato |
| Folio del ticket | Backend → paquete offline | Bloque de folios reservado por dispositivo y jornada, p. ej. `T-ORI-0042-000123`. Sin colisiones offline y sin huecos dentro del dispositivo. Los no usados se liberan o anulan al sincronizar |
| Saldo después (provisional) | App | `saldo antes − monto recibido`, sin prelación local. El ticket dice "Comprobante provisional, sujeto a aplicación" |
| Aplicación definitiva (prelación, excedentes, moratorios del día) | Backend | Al sincronizar, ADR 0006; nunca se rechaza |
| Recibo oficial | Backend | Folio definitivo, desglose por concepto y saldo definitivo. Visible en la app del cliente, por correo y reimprimible |
| Impresión | App | Se dibuja la plantilla a ESC/POS (texto + imagen raster) para impresoras térmicas Bluetooth |

Las impresoras térmicas portátiles normalmente no imprimen PDF. El PDF (Browsershot) es para el recibo oficial, el estado de cuenta, el contrato y la reimpresión en oficina. En campo se imprime ESC/POS desde la plantilla descargada.

### Por qué no calcular la prelación en la app
Duplicar el motor financiero en el teléfono crea dos verdades. Con señal, la app puede pedir al servidor la aplicación exacta y mostrarla antes de imprimir: modo en línea, que es el preferido. Sin señal imprime el provisional. El cliente recibe después el recibo oficial (push o correo), y si hubiera diferencia queda explicada en el desglose.

### Reglas de impresión
- Cada impresión y reimpresión queda registrada: dispositivo, usuario, folio, número de reimpresión y hora. La bitácora se sincroniza.
- Las reimpresiones dicen "REIMPRESIÓN n".
- Si no hay impresora o falla, el cobro no se detiene (ADR 0006). El ticket queda pendiente de imprimir, se puede reimprimir o enviar al cliente digitalmente cuando haya señal.
- Contenido mínimo:
  - Datos de la empresa.
  - Sucursal.
  - Folio y fecha/hora.
  - Gestor.
  - Cliente con nombre parcial.
  - Número de contrato.
  - Saldo antes, monto recibido, saldo después (provisional) y siguiente fecha de pago.
  - Texto legal configurable y un QR para validar el recibo.
- No se imprime PII completa (CURP/RFC) ni datos bancarios del cliente. La cuenta de depósito de la empresa sí se puede imprimir.
- Se aplican las mismas plantillas a otros comprobantes de campo: desembolso en efectivo, entrega a coordinadora, promesa de pago, convenio y visita.

## Estudio de diseño de tickets (personalización total por el usuario)
El administrador diseña el ticket en un **estudio visual** en la web. Lo que ve en la vista previa es exactamente lo que imprime la app.

### Composición
- **Lienzo** del ancho real del papel: 58 mm = 384 px u 80 mm = 576 px, a 203 dpi, con alto variable.
- **Bloques** que se arrastran, ordenan, duplican y eliminan:

| Bloque | Opciones |
|---|---|
| Texto libre | Con variables, p. ej. `{{cliente.nombre_corto}}`, `{{pago.monto}}`, `{{saldo.antes}}`, `{{saldo.despues}}`, `{{credito.numero_contrato}}`, `{{gestor.nombre}}`, `{{fecha_hora}}`, `{{folio}}`, `{{proximo_pago.fecha}}`, `{{proximo_pago.monto}}` (lista blanca, la misma de Comunicaciones) |
| Campo con etiqueta y valor | En dos columnas |
| Imagen | Logotipo o fondo/marca de agua, con intensidad y posición |
| Separador | Línea sólida, punteada o doble |
| Tabla | Desglose cuando está disponible |
| QR o código de barras | Validación del recibo y referencia de pago |
| Espacio | Vertical |
| Texto legal | Configurable |
| Firma | Línea para firma |

- **Estilo por bloque:** alineación, negrita, tamaño (normal, doble alto, doble ancho), invertido, margen y condición de visibilidad. Por ejemplo, "mostrar si hay excedente" o "solo en reimpresión".
- **Versionado:** el diseño se guarda como una especificación JSON versionada (`plantillas_ticket.diseno`, con esquema validado en el backend). Hay borrador, vista previa con datos de ejemplo, publicación con fecha de vigencia y vuelta a una versión anterior. Hay plantillas distintas por tipo de comprobante (pago, desembolso, entrega, promesa, convenio) y opcionalmente por sucursal.

### Garantía de "sale tal cual"
- Un único **motor de render en TypeScript** (paquete compartido) convierte la especificación y los datos en un mapa de bits monocromo y en comandos ESC/POS.
- El mismo código lo usan la vista previa del estudio web (Vue) y la app móvil (Expo/React Native). Se empaquetan las mismas fuentes tipográficas, así que no hay dos implementaciones que diverjan.
- Pruebas de "imagen dorada": para cada versión de plantilla se guarda el PNG esperado y se compara píxel a píxel en CI.
- El backend valida la especificación (bloques permitidos, variables de la lista blanca, tamaño de imágenes) y rasteriza las imágenes subidas al ancho del papel.
- La vista previa en la web puede incluir un botón "Imprimir prueba" hacia una impresora local por Web Bluetooth cuando el navegador lo soporte.

## Consecuencias
- Pagos: `plantillas_ticket`, render de vista previa, recibo oficial PDF y API de reimpresión.
- Sincronización: incluye la plantilla vigente, los recursos rasterizados, los saldos por cuenta y el bloque de folios. Recibe la bitácora de impresión.
- La app (fase móvil) implementa el render ESC/POS con base en este contrato.
