# Runbooks

Formato: **Síntomas → Impacto → Diagnóstico → Acción → Verificación → Después**. Cada alerta de
`infra/observabilidad/prometheus/reglas/alertas.yml` apunta a uno de estos archivos.

| Runbook | Cuándo |
|---|---|
| [caida-servidor-app.md](caida-servidor-app.md) | Un nodo web cae o falla `/listo`; 5xx elevados |
| [caida-redis.md](caida-redis.md) | redis-cache o redis-colas caído, lleno o expulsando llaves |
| [workers-caidos.md](workers-caidos.md) | Horizon detenido, colas sin consumir, outbox acumulado |
| [caida-postgresql-primario.md](caida-postgresql-primario.md) | Primario no responde |
| [replica-atrasada.md](replica-atrasada.md) | Retraso de réplica por encima del umbral |
| [cola-reportes-saturada.md](cola-reportes-saturada.md) | Backlog de `reportes` o réplica saturada |
| [restauracion-pitr.md](restauracion-pitr.md) | Recuperar a un punto en el tiempo (error humano, corrupción) |
| [auditoria.md](auditoria.md) | Filas en `bitacoras_auditoria_default` o falla al crear particiones |
| [despliegue-y-migraciones.md](despliegue-y-migraciones.md) | Procedimiento de despliegue y política expand/contract |

Reglas generales:
- Toda intervención en producción queda en el canal del incidente con hora UTC, comando y resultado.
- **Nunca** se corrigen datos financieros con UPDATE o DELETE manual: se usan reversos o
  compensaciones autorizadas (regla 9).
- Si el runbook no aplica o no funciona, escalar. No improvisar sobre la base de datos.
