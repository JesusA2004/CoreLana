# Cola de reportes saturada

**Síntomas**: backlog de `reportes` mayor a 20 por 10 min, usuarios con reportes en "en cola" por
mucho tiempo, réplica de reportes con CPU o IO al máximo, o réplica atrasada.

**Impacto**: solo reportes y exportaciones. La operación no se afecta **si** los reportes corren en
la réplica. Si en la topología mínima corren en el primario, sí puede haber impacto: actuar rápido.

## Diagnóstico
```bash
php artisan horizon:status
redis-cli -h <redis-colas> llen corelana-database-queues:reportes
```
```sql
-- en la réplica de reportes
SELECT pid, usename, now()-query_start AS dur, left(query,150)
  FROM pg_stat_activity WHERE usename='corelana_reportes' AND state='active' ORDER BY dur DESC;
-- solicitudes pendientes por empresa y tipo (tabla del dominio Cortes y reportes)
SELECT empresa_id, tipo, estado, count(*) FROM solicitudes_reporte
 WHERE estado IN ('pendiente','procesando') GROUP BY 1,2,3 ORDER BY 4 DESC;
```
Causas típicas:
- Un usuario o empresa disparó muchos reportes generales a la vez (por ejemplo, todas las
  sucursales × todos los tipos).
- Un reporte sin índice adecuado hace barrido completo de movimientos.
- Cierre de mes: pico legítimo.

## Acción
1. **No** subir `maxProcesses` de `reportes` a ciegas, porque traslada la saturación a la réplica.
   Solo se sube si la réplica tiene holgura de CPU e IO.
2. Cuota por empresa o usuario (pendiente en la app): máximo N reportes en proceso por empresa; el
   resto espera. Si no existe todavía, priorizar manualmente: cancelar los duplicados (mismo tipo,
   mismos filtros y mismo usuario) desde la UI de administración o marcándolos con la acción del
   dominio. No borrar de Redis.
3. Consulta patológica: cancelar con `pg_cancel_backend(pid)`. El reporte queda fallido con un
   mensaje. Abrir un incidente para el dominio dueño (índice o reescritura por lotes con
   `lazyById`).
4. Cierre de mes: aceptar el backlog, avisar a los usuarios del tiempo estimado y, si hay presupuesto,
   agregar temporalmente una segunda réplica de reportes.
5. Si la réplica se atrasa, aplicar `replica-atrasada.md`.

## Prevención
- Los reportes de corte leen snapshots (baratos). Los reportes "al momento" son los costosos.
- Streaming por cursor o lotes con un escritor de Excel en streaming (openspout), memoria acotada
  (`memory` 1024 MB en Horizon) y archivo directo a S3.
- Deduplicar solicitudes idénticas en curso (misma empresa, tipo, filtros y corte).
