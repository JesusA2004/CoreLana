# Decoración por temporada

La interfaz se ambienta según la fecha (Navidad, Día de Muertos, Fiestas Patrias…). Es solo decoración: nunca recibe clics, no tapa cifras, se apaga por empresa y respeta «reducir movimiento». Portado y mejorado del proyecto `capacitaciones` (docs/TEMPORADAS.md de ese repo).

## Backend (fuente única de verdad)

- `App\Nucleo\Temporadas\Temporada` (15 claves) y `ServicioTemporadas`; fechas en `config/temporadas.php` (`MM-DD` inclusive, rangos que cruzan el año, Día del Padre = tercer domingo de junio y 2 días previos, `prioridad` mayor gana en traslapes).
- Fechas evaluadas en la zona horaria de la empresa (`empresas.zona_horaria`); sin empresa (acceso) en `America/Mexico_City`.
- Orden de decisión: `TEMPORADAS_ENABLED=false` apaga todo → vista previa de sesión → empresa con `temporadas.habilitadas=false` → `TEMPORADA_FORZADA` → `temporadas.forzada` de la empresa → por fecha sin `temporadas.excluidas`.
- Ajustes por empresa en `configuraciones` (auditados por `ServicioConfiguracion`): `temporadas.habilitadas` (booleano), `temporadas.forzada` (texto, vacío = por fecha), `temporadas.excluidas` (lista).
- API: `GET /api/v1/organizacion/temporadas` (`organizacion.temporada.ver`) y `PUT` (`organizacion.temporada.configurar`) con `{habilitadas?, forzada?, excluidas?}`.
- Prop compartida perezosa `temporada` en `HandleInertiaRequests`: `{clave, nombre, desde, hasta, vista_previa}` o `null`. Nunca lanza.
- Vista previa: `?temporada=<clave>` en cualquier URL web la guarda en TU sesión; `?temporada=real` la quita. Libre en `local`/`testing`; en otros ambientes requiere `organizacion.temporada.configurar`.
- Pruebas: `tests/Feature/Nucleo/TemporadasTest.php`.

## Frontend

| Pieza | Uso |
|---|---|
| `components/temporadas/AmbienteTemporada.vue` | Capa WebGL (`alcance="contenedor"` llena su padre `relative`; `"pantalla"` fija). `intensidad="sutil"` para el shell. |
| `components/temporadas/AdornoTemporada.vue` | SVG: `posicion="panel"` (cuelga del borde superior), `"encabezado"` (hilo fino bajo el encabezado), `"marca"` (halo y destellos detrás del monograma; padre `relative isolate`). |
| `components/temporadas/ControlTemporada.vue` | Botón opcional para ocultar/mostrar la decoración (se recuerda por temporada y año). |
| `lib/temporadas/motor.ts` | three + gsap, **solo por import dinámico**: tope de FPS por equipo, pausa con pestaña oculta o fuera de vista, puntero pasivo. |
| `lib/temporadas/escenas/<clave>.ts` | Una escena por temporada; piezas en `escenas/comun.ts` (lluvia, ráfaga, listones, halo; todo en GPU). |
| `lib/temporadas/adorno.ts` | Cordones (hilo, cuentas, focos, papel picado con calado real, banderines) y colgantes; animación CSS. |
| `lib/temporadas/calidad.ts` · `toque.ts` | Perfil del equipo (núcleos, memoria, ahorro de datos, pantalla), movimiento reducido, WebGL, tono del fondo; la decoración nunca reacciona sobre un control. |

- Movimiento reducido o sin WebGL: no se descarga three/gsap; queda un fondo estático con la paleta y el adorno quieto.
- Colores: solo tokens `--festivo-*` (bloque delimitado al final de `resources/css/app.css`).
- Prueba de eventos: `window.dispatchEvent(new Event('corelana:temporada-evento'))`.
