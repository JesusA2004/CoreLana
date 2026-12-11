# Permisos y autorización de negocio

Dueño: dominio **Seguridad**. Contrato en `CLAUDE.md` → "Seguridad y permisos".

## Nombres y catálogos

- Formato obligatorio: `<dominio>.<recurso>.<accion>` en minúsculas y `snake_case` (p. ej. `caja.sesion.abrir`).
  PostgreSQL lo refuerza con un CHECK en `permissions.name`.
- **Toda acción tiene permiso**, incluidas las consultas (`.ver`) y las exportaciones (`.exportar`).
- Cada dominio declara su catálogo en `app/Dominios/<Dominio>/Permisos.php` implementando
  `App\Nucleo\Seguridad\CatalogoPermisos`:

```php
final class Permisos implements CatalogoPermisos
{
    public static function definiciones(): array
    {
        return [
            'pagos.pago.aplicar' => ['descripcion' => 'Aplicar pagos', 'sensible' => true, 'por_monto' => true],
            'pagos.pago.ver' => ['descripcion' => 'Consultar pagos'],
        ];
    }
}
```

| Bandera | Efecto |
|---|---|
| `sensible` | Operación delicada: se audita reforzadamente y la UI pide confirmación. |
| `por_monto` | Sujeto a `limites_autorizacion`. Si se envía monto y no hay límite configurado → **se niega**. |
| `dual` | Requiere autorización dual por defecto (la empresa puede cambiarlo con la configuración `seguridad.dual.<permiso>`). |

Convención para la app del cliente: los permisos terminan en `_propio` (p. ej. `creditos.estado_cuenta.ver_propio`)
o viven en el dominio `cliente`. El rol base `cliente` toma esos permisos.

## Sincronización

```
php artisan corelana:permisos:sincronizar                  # upsert idempotente de todos los catálogos
php artisan corelana:permisos:sincronizar --roles-base     # además crea/completa los roles base en cada empresa activa
php artisan corelana:permisos:sincronizar --eliminar-huerfanos
```

- Los permisos se guardan con guard **`web`**. Los tokens Sanctum (`auth:sanctum`) se evalúan contra los mismos
  permisos: el modelo `User` fija `$guard_name = 'web'`. No registre permisos con guard `sanctum`.
- Sin `--eliminar-huerfanos` nunca se borra nada; los huérfanos solo se reportan.
- En pruebas: `sincronizarPermisos()` o `asegurarPermisos([...])` (ver `tests/Soporte/Seguridad.php`).

## Roles

Spatie con equipos: **team = empresa** (`team_foreign_key = empresa_id`). Los roles son por empresa (`roles.empresa_id`
NOT NULL) y un trigger impide asignar un rol de otra empresa.

Roles base (`CrearRolesBaseEmpresa`, definidos por patrones en `CatalogoRolesBase`): administrador_empresa, director,
gerente_regional, gerente_sucursal, supervisor, analista_credito, comite, ejecutivo, cajero, gestor, tesorero,
contador, auditor, cliente. Los patrones (`fnmatch`) incorporan los permisos que agreguen otros dominios al volver a
sincronizar con `--roles-base`. La sincronización es **aditiva**: nunca quita permisos que la empresa haya personalizado.

Mapeos destacados de `CatalogoRolesBase`:
- Autoservicio: todos los roles reciben `seguridad.sesion.*_propias` (`AUTOSERVICIO_SESIONES`); el auditor además
  `seguridad.sesion.ver_todas`; la administración de seguridad (`administrador_empresa`) recibe
  `seguridad.sesion.cerrar_todas|eliminar_todas`, `seguridad.usuario.dar_de_baja|reactivar`.
- Gastos: `GASTOS_SOLICITANTE` (ejecutivo), `GASTOS_AUTORIZADOR` (gerentes), `GASTOS_PAGADOR` (cajero,
  coordinador_caja), `GASTOS_CONSULTA` (contador).
- Riesgos: `RIESGOS_ANALISIS` (analista_credito, mesa_control) en lugar de `riesgos.*`.
- Créditos: cliente → `creditos.cliente.consultar`; ejecutivo/gestor/gestor_volante → `CREDITOS_CONSULTA`
  (`creditos.*.ver`, `creditos.liquidacion.cotizar`); supervisor/gerente_sucursal → `CREDITOS_SUPERVISION`
  (+ `creditos.traspaso.crear`, `creditos.condonacion.solicitar`); gerente_regional → `CREDITOS_REGIONAL`
  (+ traspaso autorizar/ejecutar, `creditos.condonacion.autorizar` con límite por monto); contador/auditor → ver y
  exportar; administrador_empresa → todo.

**Anti-escalamiento**: al crear/editar roles, asignar roles o asignaciones, configurar límites y delegar, el actor
solo puede otorgar permisos que él mismo tiene (y límites ≤ al suyo); nunca a sí mismo.

El **superadministrador** de plataforma NO es un rol: es la bandera `users.es_superadministrador` (ver docs/seguridad.md).

## Cómo autorizar (para todos los dominios)

```php
use App\Nucleo\Seguridad\{Autorizador, AmbitoOperacion};

$autorizador = app(Autorizador::class);

// Lanza AuthorizationException (403). Subclase AutorizacionDenegada con ->motivo.
$autorizador->verificar($usuario, 'caja.sesion.abrir', new AmbitoOperacion($empresaId, sucursalId: $s->id, nodoId: $n->id, cajaId: $c->id));
$autorizador->verificar($usuario, 'pagos.pago.condonar', $ambito, BigDecimal::of('1500.00'));
$autorizador->puede($usuario, 'creditos.credito.ver');                 // bool
$autorizador->verificarAprobacion($aprobador, $solicitanteId, 'desembolsos.desembolso.autorizar', $ambito, $monto);
```

Basta con indicar el nivel más específico del ámbito: el resolutor completa los ancestros (caja → nodo → sucursal →
zona → región) desde la base, y un ámbito inconsistente (ids de otra empresa o que no corresponden entre sí) se niega.

**Semántica del ámbito**

| Ámbito | Se exige |
|---|---|
| `null` | Alguna asignación vigente en la empresa en contexto que otorgue el permiso. Para listados, filtrar después con `AutorizadorCoreLana::alcance()`. |
| `AmbitoOperacion::empresa($id)` | Asignación de **nivel empresa** (operación sobre toda la empresa). |
| `new AmbitoOperacion($id, sucursalId: …)` | Asignación de nivel empresa, de la región/zona que contiene a la sucursal, o de esa sucursal. |

Orden de evaluación (cada paso falla cerrado): empresa del ámbito = empresa en contexto → permiso existente →
restricciones (usuario bloqueado, dispositivo del token no autorizado, token de otra empresa) → superadministrador
(permitido y auditado) → asignación que cubre el ámbito **y** otorga el permiso → límite por monto → delegaciones.

Una asignación **con rol** otorga solo los permisos de ese rol en su ámbito; una asignación **sin rol** otorga los
permisos spatie del usuario en la empresa. Así, un usuario puede ser cajero en una sucursal y gerente en otra sin que
sus permisos de gerente se apliquen en la primera.

Códigos de `AutorizacionDenegada::$motivo`: `sin_contexto_empresa`, `permiso_inexistente`, `usuario_bloqueado`,
`dispositivo_no_autorizado`, `token_de_otra_empresa`, `ambito_invalido`, `ambito_de_otra_empresa`, `sin_permiso`,
`fuera_de_ambito`, `sin_limite_autorizacion`, `monto_excede_limite`, `segregacion_funciones`,
`escalamiento_privilegios`, `titular_protegido`, `rol_protegido`, y en la autorización
dual: `solicitud_no_pendiente`, `solicitud_expirada`, `solicitud_no_aprobada`, `aprobacion_duplicada`, `carga_alterada`.

## Límites por monto

`limites_autorizacion` (empresa, permiso, rol **o** usuario, `monto_maximo NUMERIC(24,2)`, moneda). Prevalece el límite
del usuario; si no tiene, se toma el **máximo** entre los roles que le otorgan el permiso en ese ámbito. Se comparan
solo límites en la moneda base de la empresa. Configuración: `ConfigurarLimiteAutorizacion`.
Si `monto` es `null` no se evalúa el límite (útil para mostrar u ocultar acciones); las operaciones con importe
**siempre** deben enviar el monto.

## Autorización dual (maker-checker)

`App\Dominios\Seguridad\Servicios\ServicioAutorizacionDual`:

1. `solicitar($solicitante, $permiso, $carga, $ambito, $monto, $recurso, aprobacionesRequeridas: 2)`: el solicitante
   debe tener el permiso en el ámbito (sin exigir el monto). Se guarda el SHA-256 de la carga canónica.
2. `aprobar()` / `rechazar()`: aprobador ≠ solicitante, con permiso, ámbito y límite suficiente; un voto por
   aprobador (votos inmutables por trigger). Un rechazo la cierra; vencida → `expirada`.
3. `consumir($solicitud, $carga)` **dentro de la transacción** de la operación: exige estado `aprobada`, misma carga
   y la marca `ejecutada` (una sola vez).

Estados: `pendiente → aprobada | rechazada | expirada | cancelada`; `aprobada → ejecutada | expirada`.
Eventos outbox: `seguridad.solicitud_autorizacion_creada|_aprobada|_rechazada`.

## Delegaciones

`CrearDelegacion` (máx. 90 días, solo permisos que el delegante tiene) / `RevocarDelegacion`. El delegado actúa con el
**ámbito y los límites del delegante**; la delegación no se re-delega y no permite aprobar solicitudes del propio
delegante. Al vencer, deja de aplicar sin intervención. Todo queda auditado.

## Catálogo de Organización y Seguridad

Organización (`organizacion.*`): region/zona/sucursal (ver, crear, editar, desactivar, exportar; sucursal también
asignar_responsable), tipo_nodo (ver, crear, editar, desactivar), nodo (ver, crear, editar, cambiar_estado,
asignar_responsable, exportar), geocerca (ver, crear, editar, desactivar, exportar), horario (ver, crear, editar,
eliminar), dispositivo (ver, autorizar, bloquear, revocar, asignar, exportar), empresa (ver, editar), configuracion
(ver, editar), suscripcion.ver, modulo (ver, activar, desactivar).

Seguridad (`seguridad.*`): usuario (ver, crear, editar, bloquear, desbloquear, dar_de_baja, reactivar, exportar),
rol (ver, crear, editar, eliminar, asignar, retirar), permiso.ver, asignacion (ver, crear, editar, revocar), limite
(ver, crear, editar, eliminar), delegacion (ver, crear, revocar), solicitud_autorizacion (ver, cancelar), sesion
(ver_propias, cerrar_propias, eliminar_propias, ver_todas, cerrar_todas, eliminar_todas), bitacora (ver, exportar).
Los antiguos `seguridad.sesion.ver|revocar` se eliminaron.

Aprobar una solicitud dual exige el **permiso de la operación**, no un permiso de Seguridad.

## Pendientes (TODO) de catálogo

- **Lectura de cartera por sucursal** para `gestor_volante` (cubre rutas de otros gestores de su sucursal): el permiso lo deben definir Cobranza/Créditos en su `Permisos.php` (p. ej. `cobranza.cartera_sucursal.ver`) y agregarlo al rol en `CatalogoRolesBase`. No se inventó desde Caja.
- Autoservicio de Comunicaciones: todos los roles base reciben `comunicaciones.*.*_propio` (`CatalogoRolesBase::AUTOSERVICIO_COMUNICACIONES`), por encima de las exclusiones de cada rol.
