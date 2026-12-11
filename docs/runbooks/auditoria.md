# Particiones de auditoría: filas en DEFAULT

`bitacoras_auditoria` está particionada por mes (`RANGE (creado_en)`) y tiene la partición
`bitacoras_auditoria_default`. El comando `corelana:auditoria:particiones` (diario, `onOneServer`)
crea los meses futuros (`corelana.auditoria.meses_particiones_futuras`, 3 por defecto).

**Síntomas**:
- `corelana_particion_default_filas{tabla="bitacoras_auditoria_default"} > 0`.
- El comando falla con
  `updated partition constraint for default partition ... would be violated by some row`.

**Causa**: el comando no corrió (scheduler caído, Redis caído o un error de permisos de DDL) y el
mes llegó sin partición, así que las filas cayeron en DEFAULT. PostgreSQL impide crear la partición
del mes mientras DEFAULT tenga filas de ese rango.

**Impacto**: ninguno funcional. La auditoría se sigue registrando. El problema es el rendimiento y
la retención, porque DEFAULT crece sin límite y las consultas por mes no podan bien.

## Diagnóstico
```sql
SELECT date_trunc('month', creado_en) AS mes, count(*)
  FROM bitacoras_auditoria_default GROUP BY 1 ORDER BY 1;
SELECT inhrelid::regclass FROM pg_inherits WHERE inhparent = 'bitacoras_auditoria'::regclass ORDER BY 1;
```

## Acción (por cada mes con filas en DEFAULT)

La tabla tiene el trigger `corelana_prohibir_modificacion()` (BEFORE UPDATE OR DELETE). Mover filas
implica **DELETE en DEFAULT**, que el trigger bloquea, y eso es correcto. El procedimiento evita
borrar filas: desprende DEFAULT, crea la partición y reubica con INSERT dentro de una ventana
controlada.

Lo ejecuta el DBA en el host migrador, con el rol dueño (`corelana_migraciones`), en ventana de
baja actividad. Las inserciones de auditoría se bloquean unos segundos durante el `DETACH` y el
`ATTACH`.

```sql
BEGIN;
SET LOCAL lock_timeout = '5s';

-- 1. Desprender DEFAULT (lock breve sobre la tabla padre)
ALTER TABLE bitacoras_auditoria DETACH PARTITION bitacoras_auditoria_default;

-- 2. Crear la partición del mes faltante (ejemplo: 2027-01)
CREATE TABLE bitacoras_auditoria_2027_01 PARTITION OF bitacoras_auditoria
    FOR VALUES FROM ('2027-01-01') TO ('2027-02-01');

-- 3. Copiar las filas de ese rango desde la DEFAULT desprendida (INSERT, no UPDATE/DELETE).
--    id es GENERATED ALWAYS: OVERRIDING SYSTEM VALUE conserva los ids originales.
INSERT INTO bitacoras_auditoria OVERRIDING SYSTEM VALUE
SELECT * FROM bitacoras_auditoria_default
 WHERE creado_en >= '2027-01-01' AND creado_en < '2027-02-01';

-- 4. Crear una DEFAULT nueva y vacía para las filas restantes (fuera de cualquier rango
--    con partición) y reubicarlas
ALTER TABLE bitacoras_auditoria_default RENAME TO bitacoras_auditoria_default_old_20270105;
CREATE TABLE bitacoras_auditoria_default PARTITION OF bitacoras_auditoria DEFAULT;
INSERT INTO bitacoras_auditoria OVERRIDING SYSTEM VALUE
SELECT * FROM bitacoras_auditoria_default_old_20270105
 WHERE NOT (creado_en >= '2027-01-01' AND creado_en < '2027-02-01');

-- 5. Verificar conteos antes de confirmar
SELECT (SELECT count(*) FROM bitacoras_auditoria_default_old_20270105) AS origen,
       (SELECT count(*) FROM bitacoras_auditoria_2027_01) +
       (SELECT count(*) FROM bitacoras_auditoria_default) AS destino;
COMMIT;
```
Notas:
- La tabla `_old_` desprendida **no se borra de inmediato**. Se conserva como evidencia hasta la
  siguiente prueba de restauración y luego se elimina con autorización y registro (no es parte de
  la tabla particionada, así que el trigger del padre no la cubre).
- Si hay varios meses, repetir el paso 2 por mes antes del paso 3 y ajustar los rangos.
- Después ejecutar `php artisan corelana:auditoria:particiones` y confirmar que crea los meses
  futuros sin error.

## Prevención
- Alerta sobre `corelana_particion_default_filas > 0` y sobre una falla del comando (log).
- Subir `meses_particiones_futuras` a 6 o más para tener margen ante caídas del scheduler.
- Aplicar el mismo patrón y comando a `puntos_rastreo` y a toda tabla particionada nueva.
