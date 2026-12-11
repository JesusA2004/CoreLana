# Productos crediticios

Dominio dueño de la **configuración** de los créditos: productos, versiones inmutables, reglas de
tasa condicionales, conceptos configurables (cargos, comisiones, seguros, IVA, moratorios),
políticas y calendarios operativos. **No calcula**: todo cálculo (tasa aplicable, tabla de
amortización, moratorios, prelación) lo hace el Motor Financiero (`app/Dominios/MotorFinanciero`)
a partir de los DTO que este dominio le entrega.

Código: `app/Dominios/Productos`. Migración: `database/migrations/2026_01_05_000100_crear_tablas_productos_crediticios.php`.
API: `routes/api/v1/productos.php`. Pruebas: `tests/Feature/Productos`, `tests/Unit/Productos`.

## 1. Modelo de datos

| Tabla | Contenido |
|---|---|
| `productos_crediticios` | Identidad del producto: `clave` única por empresa, `nombre`, `tipo`, `con_garantia`, `requiere_autorizacion_dual`, `estado`, `version_vigente_id`. |
| `versiones_producto` | Toda la configuración financiera: montos, plazos, frecuencias, método, convención de días, tasa base, moratorio, IVA, redondeo, prelación, gracia, calendario. Estado `borrador` → `publicada` → `retirada`. |
| `politicas_producto` (1:1) | Pago anticipado, liquidación, límites por cliente, elegibilidad, autorización, renovación, reestructura. |
| `niveles_autorizacion_producto` | Facultades por rango de monto (instancia/rol y número de aprobaciones). |
| `reglas_tasa` | Tasas condicionales con prioridad. |
| `cargos_producto` | Comisiones y cargos (al inicio, periódicos, eventuales). |
| `seguros_producto` | Seguros (aseguradora, cálculo, obligatoriedad). |
| `calendarios_operativos` / `dias_inhabiles` | Días de descanso semanal (ISO 1–7) y feriados por empresa, opcionalmente por sucursal. |

Reglas transversales aplicadas:

- `empresa_id` en todas las tablas, FK compuestas `(id, empresa_id)` entre padre e hijos (la BD impide
  mezclar empresas), modelos con `PerteneceAEmpresa`, API solo por `uuid`.
- Montos `NUMERIC(24,2)`, tasas/factores `NUMERIC(20,12)` como **fracción** (0.96 = 96 % anual).
  La API recibe y devuelve decimales como **cadena** y rechaza números JSON (float o entero) en
  cantidades financieras (`DecimalCadena`).
- Listas cerradas (frecuencias, prelación, segmentos, días de descanso) como arreglos PostgreSQL
  con `CHECK (... <@ ARRAY[...])`. Justificación: conservan el orden (indispensable en la prelación),
  se leen sin JOIN junto con la versión y el catálogo se valida en BD y en PHP.
- Elegibilidad con **columnas estructuradas** (no JSONB): tipos y CHECK en BD, consultables y
  sin un esquema JSON paralelo que validar.
- Tipos alineados con el motor: `MetodoAmortizacion`, `Frecuencia`, `ConvencionDias`, `TipoConcepto`,
  `EstrategiaPrelacion`, `AjusteDiaInhabil`, `BaseMoratorio`, `TipoGracia`, `TratamientoInteresGracia`
  son los enums del Motor (no se duplican).

## 2. Política de versionado

1. Un producto tiene a lo más **un borrador** (índice único parcial) y a lo más **una versión
   vigente en cualquier instante** (`EXCLUDE USING gist` sobre `tstzrange(vigente_desde, vigente_hasta)`).
2. Una versión **publicada es inmutable**. Lo garantizan:
   - Servicio: `GuardiaBorrador` bloquea la versión `FOR UPDATE` y rechaza (409) si no es borrador.
   - BD: trigger `productos_proteger_version()` sobre `versiones_producto`: en publicada solo
     admite `publicada → retirada`, cerrar `vigente_hasta` **una sola vez** y registrar el retiro;
     retirada es totalmente inmutable; no se borra nada que no sea borrador.
   - BD: trigger `productos_proteger_hijo_version()` en reglas, cargos, seguros, políticas y niveles:
     INSERT/UPDATE/DELETE solo si la versión es borrador. Toma `FOR SHARE` sobre la versión, de modo que
     una edición concurrente con la publicación (que toma `FOR UPDATE`) se serializa y falla.
3. Publicar una versión nueva solo escribe en la anterior `vigente_hasta = vigente_desde` de la nueva
   (misma marca de tiempo, precisión de microsegundos). Sus parámetros e hijos no cambian.
4. **Los créditos guardan `version_producto_id`** al originarse y leen siempre esa versión. Publicar
   o retirar versiones nunca modifica créditos existentes (probado en
   `VersionadoProductoTest::publicar una nueva versión no altera la anterior…`).
5. Una versión nueva se crea como **copia profunda** de la vigente (o de una versión publicada/retirada
   indicada): parámetros, políticas, niveles, reglas, cargos y seguros, con uuid nuevos y
   `version_origen_id` apuntando al origen.

### Cómo obtienen la configuración otros dominios

```php
$consulta = app(\App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto::class);
$consulta->versionVigente(ProductoCrediticio $producto): VersionProducto   // originar (409 si no activo)
$consulta->versionCompleta(int $versionProductoId): VersionProducto         // crédito existente
$consulta->versionVigenteEn(ProductoCrediticio $p, DateTimeInterface $t): ?VersionProducto
$consulta->configuracion(int $versionProductoId): array                     // arreglo plano (§6)
```

DTO del motor: `TraductorConfiguracionMotor` → `reglasTasa()`, `parametrosTabla()`, `conceptos()`,
`configuracionRedondeo()`, `prelacion()`, `parametrosMoratorio()`, `gracia()`, `recalculoPrepago()`,
`calendarioHabil()` (implementación de `MotorFinanciero\Contratos\CalendarioHabil`).

## 3. Reglas de tasa condicionales

Condiciones (todas opcionales; `NULL` = sin límite / todas):

| Condición | Semántica |
|---|---|
| `monto_minimo`, `monto_maximo` | **Inclusivos**: `monto_minimo ≤ monto ≤ monto_maximo` |
| `plazo_minimo`, `plazo_maximo` | Inclusivos, en número de periodos (cuotas) |
| `frecuencias` | La frecuencia solicitada debe estar en la lista |
| `ciclo_minimo`, `ciclo_maximo` | Inclusivos (ciclo del cliente) |
| `segmentos`, `sucursales` | El dato del cliente debe estar en la lista; si la regla restringe y el dato no se conoce, **no aplica** |
| `vigente_desde`, `vigente_hasta` | Fechas inclusivas (contra la fecha de la solicitud/desembolso) |

Resolución (Motor, `ResolutorTasa`): se evalúan por `prioridad` ascendente (1 primero); gana la primera
que cumple **todas** las condiciones. Si ninguna aplica se usa `tasa_base_anual` de la versión
(regla sintética `base`). Sin tasa base y sin regla aplicable, la simulación responde 422.
La tasa moratoria de la regla aplicada, si existe, prevalece sobre la de la versión.

**Ambigüedad prohibida**: dos reglas con la **misma prioridad** no pueden traslaparse en todas las
dimensiones a la vez (`ValidadorReglasTasa`, con la versión bloqueada). No se usa `EXCLUDE` en BD porque
las dimensiones de lista con `NULL` = "todas" no son expresables con btree_gist.

Ejemplo (montos con centavos):

| Prioridad | Monto | Tasa anual |
|---|---|---|
| 1 | 1,000.00 a 4,999.99 | 120 % (`1.20`) |
| 1 | 5,000.00 a 20,000.00 | 96 % (`0.96`) |

- 4,999.99 → 120 %; 5,000.00 → 96 %; 20,000.00 → 96 %.
- Si la segunda regla iniciara en 4,999.99 (o la primera terminara en 5,000.00) ambas aplicarían a un
  mismo monto: se rechaza con 422.
- Reglas con prioridad distinta sí pueden traslaparse (p. ej. prioridad 1 "segmento A → 70 %" sobre
  las anteriores); también reglas de igual prioridad disjuntas en otra dimensión (semanal vs mensual).

Al publicar además se valida que cada regla sea **alcanzable** (su rango de monto/plazo cruza el de la
versión y sus frecuencias están permitidas).

## 4. Conceptos configurables

Cargos (`tipo_concepto` ∈ `comision`, `cargo_inicial`, `cargo_adicional`) y seguros (`seguro`):

| Campo | Valores |
|---|---|
| `momento` | `al_inicio` · `periodico` · `eventual` (seguros: solo al inicio o periódico) |
| `forma_cobro` | al inicio: `descontado_desembolso` · `financiado` · `en_cuotas`; periódico: `en_cuotas`; eventual: `al_evento` |
| `tipo_calculo` | `monto_fijo` / `por_cuota` (columna `monto`) · `porcentaje_monto` / `porcentaje_saldo` (columna `tasa`, fracción por evento, no anual) |
| `periodicidad` | Solo periódicos; `NULL` = cada cuota |
| `aplica_iva` | El IVA usa `iva_tasa` de la versión; IVA de comisiones requiere `iva_sobre_comisiones` |
| `cuenta_contable_concepto` | Código de concepto que Contabilidad mapea a cuentas (reglas de contabilización) |

Ejemplos: comisión por apertura 3 % descontada (`comision`, `al_inicio`, `descontado_desembolso`,
`porcentaje_monto`, `0.03`); gastos de cobranza $150 + IVA por evento (`cargo_adicional`, `eventual`,
`al_evento`, `monto_fijo`); seguro de vida $15 por cuota (`seguro`, `periodico`, `en_cuotas`, `monto_fijo`).

Los eventuales no entran a la tabla de amortización: los causa Créditos/Cobranza al ocurrir el evento.

### Prelación de pagos

`orden_prelacion` es la lista ordenada de `TipoConcepto` (el primero se cubre primero) y
`estrategia_prelacion` `por_cuota` (cuota más antigua primero) o `por_concepto`. Al publicar se exige
que incluya todos los conceptos presentes: siempre `capital`, `interes_ordinario`, `interes_moratorio`;
`iva_interes_ordinario`/`iva_interes_moratorio` según las banderas de IVA; y por cada cargo/seguro
cobrado en cuotas o por evento su concepto y su IVA (`iva_comision`, `iva_cargo`, `iva_seguro`).
Los cargos descontados o financiados no generan saldo por concepto.

## 5. Flujo de trabajo y API (`/api/v1`)

1. `POST productos` → producto en `borrador`.
2. `POST productos/{uuid}/versiones` → borrador (copia profunda de la vigente si existe).
3. `PATCH versiones-producto/{uuid}` (parámetros, `politicas`, `niveles_autorizacion`, `calendario_operativo`),
   `POST versiones-producto/{uuid}/reglas-tasa|cargos|seguros`, `PATCH|DELETE reglas-tasa/{uuid}`, etc.
4. `POST versiones-producto/{uuid}/validar` → `{publicable, errores}` sin efectos.
5. `POST versiones-producto/{uuid}/publicar` (permiso `productos.version.publicar`). Con
   `requiere_autorizacion_dual`: primero `solicitar-publicacion` (usuario A) y luego `publicar` por
   otro usuario B (`Autorizador::verificarAprobacion`); editar el borrador anula la solicitud.
   La primera publicación activa el producto. Se audita y se emite `productos.version_publicada` (outbox).
6. `POST versiones-producto/{uuid}/clonar` → borrador desde una versión concreta.
7. `POST productos/{uuid}/suspender|reactivar|retirar`; `POST versiones-producto/{uuid}/retirar`
   (solo versiones ya reemplazadas). Retirar el producto retira y cierra su versión vigente.
8. `POST productos/{uuid}/simular` → valida contra la versión vigente (rangos inclusivos de monto y
   plazo, frecuencia, gracia, primer pago, exposición máxima y elegibilidad con los datos del cliente
   enviados) y delega al motor. Respuesta con decimales como cadena.
9. `GET versiones-producto/{uuid}/exportar` → configuración completa (auditada).
10. Calendarios: `calendarios-operativos`, `calendarios-operativos/{uuid}/dias-inhabiles`, `dias-inhabiles/{uuid}`.

Listados con paginación por cursor ordenada por `uuid` (UUIDv7; el cursor no contiene ids internos).
Errores de negocio: 422 (`errors` por campo) o 409 (estado). Permisos en `Permisos.php`
(`productos.producto.*`, `productos.version.*`, `productos.simulacion.simular`, `productos.calendario.*`).

## 6. Configuración completa (arreglo plano)

`ConsultaConfiguracionProducto::configuracion()` / `TraductorConfiguracionMotor::aArreglo()` devuelve:
`producto{uuid,clave,nombre,tipo,con_garantia}`, `version{uuid,numero_version,estado,vigente_desde,vigente_hasta}`,
`montos{moneda,minimo,maximo}`, `plazos{minimo,maximo,frecuencias}`, `amortizacion{metodo,convencion_dias,cuota_incluye_iva}`,
`tasas{tasa_base_anual,tipo_moratorio,tasa_moratoria_anual,factor_moratorio,base_moratorio,reglas[]}`,
`iva{tasa,sobre_interes,sobre_comisiones,sobre_moratorios}`, `redondeo{modo,escala,punto,ajuste_diferencia}`,
`prelacion{estrategia,orden}`, `gracia{…}`, `calendario{calendario_operativo_uuid,ajuste_dia_inhabil}`,
`cargos[]`, `seguros[]`, `politicas{pago_anticipado,liquidacion,limites_cliente,elegibilidad,autorizacion{monto_requiere_comite,niveles[]},renovacion,reestructura}`.
Decimales como cadena con escala fija (montos 2, tasas 12).

## 7. Calendarios operativos

`CalendarioHabilOperativo` implementa el contrato del motor (`esHabil`): inhábil si el día ISO está en
`dias_descanso` o la fecha está en `dias_inhabiles` (carga perezosa por año). `ConsultaDiasInhabiles`
ofrece `calendarioHabil()`, `deVersion()`, `paraSucursal()` (propio de la sucursal o el general) y
`ajustar()` (siguiente/anterior hábil). Agregar un feriado afecta cálculos futuros; los calendarios de
pago ya generados no se recalculan.

## 8. Decisiones que requieren validación financiera / legal

1. **Moratorio**: tasa propia o factor sobre la ordinaria (p. ej. 1.5×) y base `capital_vencido` o
   `cuota_vencida`. Validar límites legales/usura y si procede IVA sobre moratorios.
2. **IVA**: tasa por versión (16 % general; 8 % región fronteriza). Seguros de vida suelen estar
   exentos: confirmar por tipo de seguro antes de marcar `aplica_iva`.
3. **Comisiones**: cobro descontado vs financiado cambia el CAT y el monto que genera interés;
   validar transparencia (CAT, contrato de adhesión, registro de comisiones ante la autoridad).
4. **Tasa base como respaldo**: si una versión tiene reglas y tasa base, la base aplica cuando ninguna
   regla aplica. Confirmar que es la intención comercial (o dejar la base vacía para forzar cobertura).
5. **Elegibilidad en simulación**: se valida solo con los datos enviados; Originación debe enviar todos.
6. **Pago anticipado / liquidación**: penalizaciones y tratamiento de intereses (`devengados_a_la_fecha`
   vs `periodo_completo`) sujetos a la regulación aplicable al producto.
7. **Renovación** (porcentaje pagado o cuotas mínimas, liquidar con el nuevo crédito) y **reestructura**
   (máximo de veces, comité): validar con riesgos y normativa contable de reestructuras.
8. **Redondeo**: modo y escala de la cuota (p. ej. pesos enteros hacia arriba); la diferencia se absorbe
   en la última cuota.

## 9. Pendientes conocidos

- El motor aún no soporta: cargo inicial **prorrateado en cuotas** y conceptos periódicos con
  **periodicidad distinta** a la frecuencia de pago. Se pueden guardar, pero la validación de
  publicación los rechaza hasta que el motor los implemente.
- `punto_redondeo = por_cuota` no tiene correspondencia directa en `ConfiguracionRedondeo` del motor
  (que redondea por concepto); hoy solo se mapean modo y escala.
- Revolvente: tipo en catálogo, no habilitado.
