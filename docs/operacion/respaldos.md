# Respaldos de PostgreSQL (pgBackRest + WAL + PITR)

Política, objetivos RPO/RTO y failover: `docs/backup-recovery.md`. Configuración:
`infra/backup/pgbackrest.conf`, timers `infra/backup/systemd/`, prueba automática
`infra/backup/probar-restauracion.sh`, runbook `docs/runbooks/restauracion-pitr.md`.
Este documento es la guía operativa: qué hacer, en qué orden y cómo saber que funcionó.

## 1. Decisiones

| Tema | Decisión |
|---|---|
| Herramienta | pgBackRest (full + diferencial + archivado WAL continuo). `pg_dump` NO es estrategia de recuperación |
| Dónde corre PostgreSQL | VM/bare metal o servicio administrado; **no** en el compose de staging. Si es administrado, se usa su PITR nativo y este documento aplica a la verificación y al simulacro |
| Repositorio | S3 cifrado en el cliente (`aes-256-cbc`), bucket privado y versionado; repo2 en otra región con Object Lock desde la topología intermedia |
| RPO | ≤ 1 min (`archive_timeout=60s`, `archive-async`) |
| Retención en línea | 4 full semanales (≈ 4 semanas de PITR) + 7 diferenciales |
| Retención larga | Mensual a repo2, años según regulación (por confirmar con cumplimiento) |
| Cifrado | Frase en el gestor de secretos **y** en sobre sellado fuera de línea. Sin ella no hay recuperación |

Datos fuera de PostgreSQL:
- **S3 de documentos** (`empresas/{uuid}/...`): versionado + replicación entre regiones. Los
  expedientes no expiran; las exportaciones sí (regenerables).
- **Archivo de auditoría** (`corelana:auditoria:archivar`): el disco `CORELANA_ARCHIVO_DISCO` debe
  tener Object Lock; el DETACH/DROP de partición solo ocurre tras verificar el archivo
  (docs/retencion-datos.md).
- **Redis**: no se respalda. Las colas se reconstruyen desde el outbox y reintentos idempotentes.
- **Secretos**: en el gestor de secretos, nunca dentro del respaldo de la base.

## 2. Puesta en marcha (una vez por clúster)

1. `infra/postgresql/primario.conf`: `wal_level=replica`, `archive_mode=on`,
   `archive_command='pgbackrest --stanza=corelana archive-push %p'`, `archive_timeout=60`.
2. Variables del servicio (del gestor de secretos): `PGBACKREST_REPO1_S3_KEY`,
   `PGBACKREST_REPO1_S3_KEY_SECRET` (o rol IAM), `PGBACKREST_REPO1_CIPHER_PASS`.
3. `sudo -u postgres pgbackrest --stanza=corelana stanza-create` y luego `check`.
4. Primer full manual: `pgbackrest --stanza=corelana --type=full backup`.
5. Activar timers `corelana-respaldo-full`, `corelana-respaldo-diff`, `corelana-prueba-restauracion`.
6. Exportar métricas (`infra/observabilidad/textfile/backup-metricas.sh`) y confirmar las alertas
   `RespaldoCompletoVencido`, `ArchivadoWalFallando`, `ArchivadoWalDetenido`, `PruebaRestauracionVencida`.

Cuidado con `archive-push-queue-max=20GiB`: si S3 cae mucho tiempo, pgBackRest **descarta WAL**
para no llenar el disco y la cadena de PITR se rompe desde ese punto: tras el incidente, tomar
un full nuevo de inmediato.

## 3. Restauración a un punto en el tiempo (resumen)

Procedimiento completo: `docs/runbooks/restauracion-pitr.md`.

1. Determinar el instante objetivo en **UTC** con la bitácora de auditoría y los logs (`id_correlacion`).
2. Restaurar en un host **nuevo** (nunca encima del primario dañado):
   `pgbackrest --stanza=corelana --delta --type=time "--target=2026-12-18 15:04:00+00" --target-action=pause restore`.
3. Verificar (sección 5) con la recuperación en pausa; si es correcto, `pg_wal_replay_resume()` y promover.
4. Reapuntar la aplicación (secreto `DB_HOST`) y reconstruir réplicas desde el nuevo primario.
5. Operaciones móviles posteriores al punto: los dispositivos conservan sus operaciones hasta el
   acuse (ADR 0006) y las reenvían con la misma llave idempotente. Lo capturado en web entre el
   punto y el incidente se reconcilia desde los logs como operaciones nuevas autorizadas, nunca
   con UPDATE directo.

## 4. Simulacro de restauración

- **Mensual automático** (`probar-restauracion.sh`): restaura el último respaldo en un host aislado,
  corre las verificaciones y publica `corelana_backup_prueba_restauracion_timestamp`.
- **Trimestral manual (PITR)**: una persona distinta a quien configuró los respaldos ejecuta el
  runbook a un instante elegido al azar, cronometra el RTO y lo anota en `docs/backup-recovery.md` §2.

## 5. Verificación de una restauración

Sobre la base restaurada (nunca sobre producción), con un contenedor `CORELANA_ROL=comando`:

```bash
php artisan migrate:status                           # sin pendientes ni desconocidas
php artisan corelana:creditos:verificar-integridad   # saldos = suma de movimientos
```

```sql
SELECT max(registrado_en) FROM movimientos_credito;          -- <= instante objetivo
SELECT count(*) FROM eventos_outbox WHERE publicado_en IS NULL; -- se republicará (consumidores idempotentes)
SELECT inhrelid::regclass FROM pg_inherits
 WHERE inhparent = 'bitacoras_auditoria'::regclass ORDER BY 1 DESC LIMIT 3;  -- particiones vigentes
```

Éxito: verificación de integridad sin diferencias, `/listo` = 200 contra la base restaurada y RTO
dentro del objetivo.

## 6. Pendientes antes de producción

- [ ] Elegir proveedor S3 y crear buckets (repo1, repo2 con Object Lock).
- [ ] Frase de cifrado en el gestor de secretos y en sobre sellado (dos custodios).
- [ ] Confirmar con cumplimiento la retención larga de datos financieros y PII.
- [ ] Primer simulacro PITR completo con RTO registrado.
