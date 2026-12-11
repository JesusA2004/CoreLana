# ADR 0003 — Aislamiento multiempresa

- **Estado**: aceptado (capa 1 y 2). RLS en evaluación (capa 3).
- **Fecha**: 2026-12

## Contexto
Una instalación atiende varios corporativos y empresas. Una fuga de datos entre empresas
(clientes, saldos, PII) es el peor incidente posible. Hay que equilibrar el aislamiento con el
costo operativo de cientos de empresas.

## Decisión
**Base compartida, esquema compartido, columna `empresa_id`**, con defensa en capas:

1. **Aplicación (obligatoria)**: toda tabla de negocio tiene `empresa_id` NOT NULL con FK. Los
   modelos usan `PerteneceAEmpresa`, que **falla cerrado** sin contexto de empresa. Los jobs llevan
   `empresaId` (`MantenerContextoEmpresa`). Las llaves de caché, rutas de archivo (`empresas/{uuid}/`),
   exportaciones y eventos incluyen la empresa.
2. **Esquema (obligatoria)**: los únicos de negocio incluyen `empresa_id` y los índices empiezan por
   `empresa_id`. Las FK compuestas `(empresa_id, x_id)` se recomiendan donde una referencia cruzada
   entre empresas sería catastrófica (por ejemplo, pago → crédito).
3. **Base de datos (en evaluación)**: Row Level Security con
   `current_setting('corelana.empresa_id', true)` fijado con
   `set_config(..., true)` **por transacción**, compatible con PgBouncer en modo transacción.
   Análisis completo en `docs/postgresql.md` §6. Flag `CORELANA_RLS` (por defecto `false`).
4. **Pruebas**: una suite de aislamiento con dos empresas que verifica que ninguna consulta, API ni
   exportación cruza datos. Es obligatoria para cada dominio.

## Escalamiento futuro (E5+)
Si el primario se satura, se separa **por grupos de empresas** (o corporativos grandes) en bases
físicas distintas, con un enrutador de conexión por tenancy (una conexión por "celda"). Es posible
sin reescribir porque todo ya está particionado lógicamente por `empresa_id` y los identificadores
públicos son UUIDv7 globalmente únicos. Las tablas de plataforma (planes, corporativos) quedan en
una base central. Esto se decide con datos de carga, no por adelantado.

## Consecuencias
- (+) Operación simple: una migración, un respaldo y un pool de conexiones para todas las empresas.
- (+) Los reportes de plataforma o corporativo son posibles con permisos explícitos.
- (−) El aislamiento depende de la disciplina del código hasta que RLS esté activo. Se mitiga con
  el patrón que falla cerrado y con la suite de aislamiento.
- (−) El "vecino ruidoso" (una empresa grande que satura) se mitiga con cuotas por empresa en las
  colas de reportes y con rate limiting por empresa en la API.

## Alternativas descartadas
- **Esquema por empresa**: migraciones N veces, `search_path` incompatible con PgBouncer en modo
  transacción si se fija por sesión, y catálogo enorme con cientos de empresas.
- **Base por empresa**: costo operativo y de conexiones prohibitivo para empresas pequeñas. Se
  conserva solo como opción de "celdas" para E5+.
