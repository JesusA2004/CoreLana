# Restauración a un punto en el tiempo (PITR)

**Cuándo**: error humano o de software que dañó datos (por ejemplo, una migración que borró una
columna con datos, o un proceso masivo erróneo) o corrupción. **No** se usa para "deshacer" una
operación financiera válida; para eso existen los reversos.

> PITR restaura **toda la base** a un instante. Todo lo posterior a ese instante se pierde en la
> instancia restaurada. Por eso casi siempre se restaura **en paralelo**, se extraen los datos
> correctos y se corrige en producción con operaciones autorizadas. Reemplazar producción es la
> última opción y requiere la decisión de dirección.

## 1. Determinar el instante objetivo
- Buscar en `bitacoras_auditoria` y en los logs (`id_correlacion`) el momento exacto del daño.
  `log_statement='ddl'` registra las migraciones y DDL con hora.
- Objetivo = **un segundo antes** del primer cambio dañino, en UTC.
- Verificar que existe respaldo: `pgbackrest --stanza=corelana info`. El objetivo debe ser
  posterior al inicio del full más viejo retenido.

## 2. Restauración paralela (recomendada)
En un host aislado (el de pruebas de restauración), sin acceso de las apps:
```bash
sudo -u postgres /srv/corelana/bin/probar-restauracion.sh --objetivo "2026-12-01 10:14:59+00"
```
Para conservar la instancia y consultarla, ejecutar los pasos del script a mano sin el `trap` de
limpieza:
```bash
sudo -u postgres pgbackrest --stanza=corelana --pg1-path=/var/lib/postgresql/pitr \
     --type=time --target="2026-12-01 10:14:59+00" --target-action=promote \
     --archive-mode=off restore
# crear postgresql.conf/pg_hba.conf mínimos (ver probar-restauracion.sh), puerto 55432
sudo -u postgres /usr/lib/postgresql/18/bin/pg_ctl -D /var/lib/postgresql/pitr -l /tmp/pitr.log start
```
Después:
1. Extraer los datos afectados (`\copy (SELECT ...) TO 'archivo.csv'`).
2. Preparar la corrección en producción como **operación autorizada y auditada**: un comando
   artisan del dominio dueño, revisado y con doble autorización. Nunca un UPDATE manual sobre
   tablas inmutables.
3. Apagar y borrar la instancia temporal. Contiene PII, así que el disco debe estar cifrado y el
   acceso registrado.

## 3. Reemplazo de producción (último recurso)
Solo con aprobación explícita (dirección más responsable de cumplimiento), aceptando la pérdida de
todo lo posterior al objetivo.
1. Modo mantenimiento: `php artisan down --retry=60` en todos los nodos. Detener Horizon, outbox y
   scheduler.
2. Exportar del primario actual todo lo registrado **después** del objetivo (pagos, recibos y
   movimientos con `registrado_en > objetivo`) para recapturarlo.
3. Restaurar en el primario (o en un servidor nuevo):
   `pgbackrest --stanza=corelana --delta --type=time --target="..." --target-action=promote restore`.
4. Reconstruir las réplicas desde el nuevo timeline y lanzar un full inmediato.
5. Recapturar las operaciones posteriores (con sus mismas `Idempotency-Key` cuando existan).
   Las apps móviles re-sincronizan solas.
6. `php artisan up`. Conciliar caja y bancos del día.

## Verificación
Las verificaciones de integridad de `probar-restauracion.sh`, conciliación de caja y de saldos de
los créditos afectados, y la firma del responsable de operaciones.
