# Caída de un servidor de aplicación (web)

**Síntomas**: HAProxy marca `web/webN` en DOWN, alerta de 5xx o de latencia, y
`phpfpm_up == 0`.

**Impacto**: con 2 o más nodos, ninguno (HAProxy redistribuye). Los nodos web no tienen estado,
así que no se pierden datos ni sesiones (están en Redis). Con 1 nodo (topología mínima), el
servicio está caído.

## Diagnóstico
1. ¿Un nodo o todos? Revisar `http://<lb>:8404/stats`. Si son **todos**, el problema es común: BD,
   Redis, un despliegue reciente o `.env`. Ir a `/listo` y a los otros runbooks.
2. En el nodo:
   ```bash
   systemctl status nginx php8.4-fpm
   curl -s -H 'Host: corelana.interno' http://127.0.0.1/nginx-salud
   curl -s -H 'Host: corelana.interno' http://127.0.0.1/up
   curl -s -H 'Host: corelana.interno' http://127.0.0.1/listo
   journalctl -u php8.4-fpm --since '-15 min' | tail -50
   df -h /srv /var/log ; free -m
   readlink -f /srv/corelana/current        # ¿release esperado?
   ```
3. Si hay `max_children reached` en el log de fpm: saturación. Revisar si la BD está lenta, porque
   los workers esperan consultas. Subir `max_children` no ayuda si el cuello es la BD.

## Acción
- **Despliegue reciente** con falla: `sudo /srv/corelana/bin/rollback.sh --rol web` (solo código).
- **Proceso caído**: `systemctl restart php8.4-fpm nginx`.
- **Disco lleno**: rotar o limpiar `/var/log` y releases viejos. Nunca borrar `shared/`.
- **Nodo irrecuperable**: `set server web/webN state maint` en HAProxy, aprovisionar un nodo nuevo
  con la misma receta y desplegar el release actual (`deploy.sh --rol web`). Se reemplaza, no se
  repara en caliente.

## Verificación
`/listo` en 200 desde el LB, el nodo en UP en HAProxy, y p95 y 5xx de vuelta a la línea base.

## Después
Documentar la causa. Si fue saturación, revisar `docs/capacity-planning.md` y el número de nodos.
