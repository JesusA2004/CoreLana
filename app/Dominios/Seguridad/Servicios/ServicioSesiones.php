<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Seguridad\Datos\AgenteUsuario;
use App\Dominios\Seguridad\Datos\DireccionIp;
use App\Dominios\Seguridad\Datos\SesionAcceso;
use App\Dominios\Seguridad\Enums\EstadoSesion;
use App\Dominios\Seguridad\Enums\TipoSesion;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Ramsey\Uuid\Uuid;
use stdClass;
use Throwable;

/**
 * Módulo de sesiones: registro durable (historial_sesiones), vista unificada web + app (SesionAcceso),
 * cierre individual/masivo, eliminación de registros cerrados y revocación total (bajas/bloqueos).
 *
 * Vínculo sesión web ↔ historial: al iniciar sesión se guarda el uuid del historial en los datos de la
 * sesión (clave CLAVE_SESION), que sobreviven a la regeneración del id que hace Fortify. Las sesiones
 * sin esa clave (anteriores al módulo) reciben un uuid derivado del HMAC de su id. Las sesiones app
 * usan el uuid público del token. Nunca se exponen ni persisten el id de sesión o el token.
 *
 * Las operaciones que modifican estado se ejecutan en transacción y se auditan; el llamador decide
 * permisos y ámbito (ver ControladorSesiones / ServicioTitulares).
 */
final class ServicioSesiones
{
    public const CLAVE_SESION = '_seguridad_sesion';

    public function __construct(private readonly Auditoria $auditoria) {}

    // ---------------------------------------------------------------- registro

    /**
     * Inicio de sesión web (evento Login del guard web). Devuelve el uuid del historial.
     */
    public function registrarInicioWeb(User $usuario, Session $sesion, ?Request $solicitud): string
    {
        $anterior = $sesion->get(self::CLAVE_SESION);

        if (is_string($anterior) && Str::isUuid($anterior)) {
            $this->marcar([$anterior], EstadoSesion::Cerrada, 'nuevo_inicio_de_sesion', $usuario->id);
        }

        $uuid = (string) Str::uuid7();
        $agente = AgenteUsuario::analizar($solicitud?->userAgent());

        DB::table('historial_sesiones')->insert([
            'uuid' => $uuid,
            'usuario_id' => $usuario->id,
            'tipo' => TipoSesion::Web->value,
            'estado' => EstadoSesion::Activa->value,
            'navegador' => $agente->navegador,
            'sistema_operativo' => $agente->sistemaOperativo,
            'ip_minimizada' => DireccionIp::minimizar($solicitud?->ip()),
            'iniciada_en' => now(),
            'ultima_actividad_en' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sesion->put(self::CLAVE_SESION, $uuid);
        $this->auditoria->registrar('seguridad.sesion.iniciada', $usuario, null, null, ['sesion_uuid' => $uuid, 'tipo' => TipoSesion::Web->value]);

        return $uuid;
    }

    /** Cierre voluntario de la sesión web (evento Logout). */
    public function registrarCierreWeb(int $usuarioId, ?string $uuid): void
    {
        if ($uuid !== null && Str::isUuid($uuid)) {
            $this->marcar([$uuid], EstadoSesion::Cerrada, 'cierre_de_sesion', $usuarioId, $usuarioId);
        }
    }

    /** Alta de una sesión app (token de dispositivo recién emitido). */
    public function registrarToken(User $usuario, PersonalAccessToken $token, Dispositivo $dispositivo, ?Request $solicitud): void
    {
        $agente = AgenteUsuario::analizar($solicitud?->userAgent());
        $expira = $token->getAttribute('expires_at');

        DB::table('historial_sesiones')->insert([
            'uuid' => (string) $token->getAttribute('uuid'),
            'usuario_id' => $usuario->id,
            'empresa_id' => (int) $token->getAttribute('empresa_id'),
            'tipo' => TipoSesion::App->value,
            'estado' => EstadoSesion::Activa->value,
            'dispositivo_id' => $dispositivo->id,
            'dispositivo_nombre' => $dispositivo->nombre === null ? null : mb_substr($dispositivo->nombre, 0, 120),
            'dispositivo_modelo' => $dispositivo->modelo === null ? null : mb_substr($dispositivo->modelo, 0, 120),
            'plataforma' => $dispositivo->plataforma->value,
            'version_app' => $dispositivo->version_app === null ? null : mb_substr($dispositivo->version_app, 0, 40),
            'navegador' => $agente->navegador,
            'sistema_operativo' => $agente->sistemaOperativo,
            'ip_minimizada' => DireccionIp::minimizar($solicitud?->ip()),
            'iniciada_en' => now(),
            'ultima_actividad_en' => now(),
            'expira_en' => $expira,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Marca como cerradas sesiones ACTIVAS del historial (no toca sessions ni tokens).
     *
     * @param  array<mixed>  $uuids  se descartan valores que no sean uuid
     */
    public function marcar(array $uuids, EstadoSesion $estado, string $motivo, ?int $actorId, ?int $usuarioId = null): int
    {
        $uuids = array_values(array_filter($uuids, static fn ($u) => is_string($u) && Str::isUuid($u)));

        if ($uuids === [] || $estado === EstadoSesion::Activa) {
            return 0;
        }

        return DB::table('historial_sesiones')
            ->whereIn('uuid', $uuids)
            ->where('estado', EstadoSesion::Activa->value)
            ->when($usuarioId !== null, fn ($q) => $q->where('usuario_id', $usuarioId))
            ->update([
                'estado' => $estado->value,
                'motivo_cierre' => mb_substr($motivo, 0, 40),
                'cerrada_en' => now(),
                'cerrada_por' => $actorId,
                'ultima_actividad_en' => DB::raw('COALESCE((SELECT t.last_used_at FROM personal_access_tokens t WHERE t.uuid = historial_sesiones.uuid), ultima_actividad_en)'),
                'updated_at' => now(),
            ]);
    }

    /** uuid de la sesión con la que se hace la solicitud (token o sesión web). */
    public function uuidActual(Request $solicitud): ?string
    {
        $usuario = $solicitud->user();
        $token = $usuario instanceof User ? $usuario->currentAccessToken() : null;

        if ($token instanceof PersonalAccessToken) {
            $uuid = $token->getAttribute('uuid');

            return is_string($uuid) ? $uuid : null;
        }

        if (! $solicitud->hasSession()) {
            return null;
        }

        $guardado = $solicitud->session()->get(self::CLAVE_SESION);

        return is_string($guardado) && Str::isUuid($guardado) ? $guardado : self::uuidDerivado($solicitud->session()->getId());
    }

    // ---------------------------------------------------------------- consulta

    /**
     * Sincroniza el historial con el estado real: crea registros de sesiones web vivas sin historial,
     * marca expiradas las web que ya no existen (o vencieron por inactividad), borra tokens vencidos
     * (el trigger los marca expirados) y revoca registros app cuyo token ya no existe.
     */
    public function conciliar(User $usuario): void
    {
        $vivas = $this->sesionesWeb($usuario->id);

        DB::transaction(function () use ($usuario, $vivas): void {
            $vigentes = array_filter($vivas, static fn (stdClass $f) => ! $f->expirada);
            $existentes = $vivas === [] ? [] : DB::table('historial_sesiones')->whereIn('uuid', array_keys($vivas))->pluck('estado', 'uuid')->all();

            foreach ($vigentes as $uuid => $fila) {
                if (! isset($existentes[$uuid])) {
                    $agente = AgenteUsuario::analizar($fila->user_agent);
                    $momento = CarbonImmutable::createFromTimestamp((int) $fila->last_activity);
                    DB::table('historial_sesiones')->insertOrIgnore([
                        'uuid' => $uuid, 'usuario_id' => $usuario->id, 'tipo' => TipoSesion::Web->value, 'estado' => EstadoSesion::Activa->value,
                        'navegador' => $agente->navegador, 'sistema_operativo' => $agente->sistemaOperativo,
                        'ip_minimizada' => DireccionIp::minimizar($fila->ip_address), 'iniciada_en' => $momento, 'ultima_actividad_en' => $momento,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                } elseif ($existentes[$uuid] !== EstadoSesion::Activa->value) {
                    // Falla cerrado: una sesión cuyo registro ya está cerrado no puede seguir viva.
                    DB::table('sessions')->where('id', $fila->id)->delete();
                }
            }

            $expiradas = array_filter($vivas, static fn (stdClass $f) => $f->expirada);

            if ($expiradas !== []) {
                DB::table('sessions')->whereIn('id', array_map(static fn (stdClass $f) => $f->id, $expiradas))->delete();
            }

            DB::table('historial_sesiones')
                ->where('usuario_id', $usuario->id)->where('tipo', TipoSesion::Web->value)->where('estado', EstadoSesion::Activa->value)
                ->whereNotIn('uuid', array_keys($vigentes))
                ->update(['estado' => EstadoSesion::Expirada->value, 'motivo_cierre' => 'inactividad', 'cerrada_en' => now(), 'updated_at' => now()]);

            $vencidos = $usuario->tokensPersonales()->whereNotNull('expires_at')->where('expires_at', '<=', now());
            $this->marcar((clone $vencidos)->whereNotNull('uuid')->pluck('uuid')->map(fn ($u) => (string) $u)->all(), EstadoSesion::Expirada, 'token_vencido', null, $usuario->id);
            $vencidos->delete();

            DB::table('historial_sesiones as h')
                ->where('h.usuario_id', $usuario->id)->where('h.tipo', TipoSesion::App->value)->where('h.estado', EstadoSesion::Activa->value)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('personal_access_tokens as t')->whereColumn('t.uuid', 'h.uuid'))
                ->update(['estado' => EstadoSesion::Revocada->value, 'motivo_cierre' => 'token_eliminado', 'cerrada_en' => now(), 'updated_at' => now()]);
        });
    }

    /**
     * Lista paginada (cursor) de sesiones del titular, más recientes primero.
     *
     * @param  array{empresa_id?: int|null, estado?: string|null, por_pagina?: int, actual?: string|null, ip_completa?: bool}  $opciones
     *                                                                                                                                    empresa_id: restringe a sesiones web + app de esa empresa (vistas de administración).
     *                                                                                                                                    estado: activas | cerradas | activa | cerrada | revocada | expirada (null = todas).
     * @return array{datos: list<SesionAcceso>, por_pagina: int, siguiente_cursor: string|null, anterior_cursor: string|null}
     */
    public function listar(User $titular, array $opciones = []): array
    {
        $this->conciliar($titular);

        $vivas = $this->sesionesWeb($titular->id);
        $estado = $opciones['estado'] ?? null;
        $actual = $opciones['actual'] ?? null;
        $ipCompleta = $opciones['ip_completa'] ?? false;
        $vida = self::vidaSesionSegundos();

        $paginador = $this->consultaTitular($titular, $opciones['empresa_id'] ?? null, 'h')
            ->leftJoin('personal_access_tokens as t', 't.uuid', '=', 'h.uuid')
            ->leftJoin('dispositivos as d', 'd.id', '=', 'h.dispositivo_id')
            ->leftJoin('empresas as e', 'e.id', '=', 'h.empresa_id')
            ->leftJoin('users as c', 'c.id', '=', 'h.cerrada_por')
            ->when($estado === 'activas', fn ($q) => $q->where('h.estado', EstadoSesion::Activa->value))
            ->when($estado === 'cerradas', fn ($q) => $q->where('h.estado', '<>', EstadoSesion::Activa->value))
            ->when(EstadoSesion::tryFrom((string) $estado) !== null, fn ($q) => $q->where('h.estado', $estado))
            ->orderByDesc('h.iniciada_en')->orderByDesc('h.id')
            ->select([
                'h.id', 'h.uuid', 'h.tipo', 'h.estado', 'h.dispositivo_nombre', 'h.dispositivo_modelo', 'h.plataforma', 'h.version_app',
                'h.navegador', 'h.sistema_operativo', 'h.ip_minimizada', 'h.iniciada_en', 'h.ultima_actividad_en', 'h.expira_en',
                'h.cerrada_en', 'h.motivo_cierre', 't.last_used_at as token_ultimo_uso', 't.expires_at as token_expira',
                'd.uuid as dispositivo_uuid', 'd.nombre as d_nombre', 'd.modelo as d_modelo', 'd.version_app as d_version',
                'e.uuid as empresa_uuid', 'e.nombre_comercial as empresa_nombre', 'c.uuid as cerrada_por_uuid', 'c.name as cerrada_por_nombre',
            ])
            ->cursorPaginate(max(1, min(100, (int) ($opciones['por_pagina'] ?? 25))));

        $convertir = function (stdClass $f) use ($vivas, $actual, $ipCompleta, $vida): SesionAcceso {
            $tipo = TipoSesion::from($f->tipo);
            $estadoSesion = EstadoSesion::from($f->estado);
            $viva = $tipo === TipoSesion::Web && $estadoSesion === EstadoSesion::Activa ? ($vivas[$f->uuid] ?? null) : null;
            $agente = $viva !== null && $f->navegador === null ? AgenteUsuario::analizar($viva->user_agent) : null;

            $ultima = match (true) {
                $viva !== null => CarbonImmutable::createFromTimestamp((int) $viva->last_activity),
                $f->token_ultimo_uso !== null => self::fecha($f->token_ultimo_uso),
                default => self::fecha($f->ultima_actividad_en),
            };

            $expira = match (true) {
                $viva !== null => CarbonImmutable::createFromTimestamp((int) $viva->last_activity + $vida),
                $f->token_expira !== null => self::fecha($f->token_expira),
                default => self::fecha($f->expira_en),
            };

            $ip = $viva !== null && $ipCompleta ? $viva->ip_address : ($ipCompleta ? $f->ip_minimizada : DireccionIp::enmascarar($viva->ip_address ?? $f->ip_minimizada));

            return new SesionAcceso(
                uuid: $f->uuid,
                tipo: $tipo,
                estado: $estadoSesion,
                esActual: $actual !== null && $actual === $f->uuid && $estadoSesion === EstadoSesion::Activa,
                dispositivo: $tipo === TipoSesion::App ? [
                    'uuid' => $f->dispositivo_uuid,
                    'nombre' => $f->d_nombre ?? $f->dispositivo_nombre,
                    'modelo' => $f->d_modelo ?? $f->dispositivo_modelo,
                    'plataforma' => $f->plataforma,
                    'version_app' => $f->d_version ?? $f->version_app,
                ] : null,
                navegador: $f->navegador ?? $agente?->navegador,
                sistemaOperativo: $f->sistema_operativo ?? $agente?->sistemaOperativo,
                ip: $ip,
                empresa: $f->empresa_uuid === null ? null : ['uuid' => $f->empresa_uuid, 'nombre' => $f->empresa_nombre],
                iniciadaEn: self::fecha($f->iniciada_en) ?? CarbonImmutable::now(),
                ultimaActividadEn: $ultima,
                expiraEn: $estadoSesion === EstadoSesion::Activa ? $expira : null,
                cerradaEn: self::fecha($f->cerrada_en),
                cerradaPor: $f->cerrada_por_uuid === null ? null : ['uuid' => $f->cerrada_por_uuid, 'nombre' => $f->cerrada_por_nombre],
                motivo: $f->motivo_cierre,
            );
        };

        /** @var list<stdClass> $filas */
        $filas = $paginador->items();

        return [
            'datos' => array_map($convertir, $filas),
            'por_pagina' => $paginador->perPage(),
            'siguiente_cursor' => $paginador->nextCursor()?->encode(),
            'anterior_cursor' => $paginador->previousCursor()?->encode(),
        ];
    }

    // ---------------------------------------------------------------- acciones

    /**
     * Cierra UNA sesión activa del titular. Si la cierra él mismo queda «cerrada»; si la cierra otro
     * (administrador) queda «revocada». Devuelve el tipo de la sesión cerrada.
     */
    public function cerrar(User $titular, string $uuid, User $actor, ?int $empresaId): TipoSesion
    {
        return DB::transaction(function () use ($titular, $uuid, $actor, $empresaId): TipoSesion {
            $fila = $this->consultaTitular($titular, $empresaId)->where('uuid', $uuid)->lockForUpdate()->first(['id', 'uuid', 'tipo', 'estado']);

            if ($fila === null) {
                throw new ExcepcionApi(404, 'sesion_no_encontrada', 'La sesión no existe.');
            }

            if ($fila->estado !== EstadoSesion::Activa->value) {
                throw new ExcepcionApi(409, 'sesion_no_activa', 'La sesión ya está cerrada.');
            }

            $propia = $actor->id === $titular->id;
            $tipo = TipoSesion::from($fila->tipo);
            $estado = $propia ? EstadoSesion::Cerrada : EstadoSesion::Revocada;
            $motivo = $propia ? 'cerrada_por_usuario' : 'revocada_por_administrador';

            $this->marcar([$uuid], $estado, $motivo, $actor->id, $titular->id);

            if ($tipo === TipoSesion::Web) {
                $this->eliminarSesionesWeb($titular, [$uuid]);
            } else {
                $titular->tokensPersonales()->where('uuid', $uuid)->delete();
            }

            $this->auditoria->registrar('seguridad.sesion.cerrada', $titular, ['estado' => 'activa'], ['estado' => $estado->value], [
                'sesion_uuid' => $uuid, 'tipo' => $tipo->value, 'motivo' => $motivo,
            ]);

            return $tipo;
        });
    }

    /**
     * Cierra todas las sesiones activas del titular (opcionalmente excepto una). Con $empresaId solo
     * cierra los tokens de esa empresa (las sesiones web siempre se cierran: son multiempresa).
     */
    public function cerrarTodas(User $titular, User $actor, ?int $empresaId, ?string $excepto): int
    {
        $this->conciliar($titular);

        return DB::transaction(function () use ($titular, $actor, $empresaId, $excepto): int {
            $propia = $actor->id === $titular->id;
            $estado = $propia ? EstadoSesion::Cerrada : EstadoSesion::Revocada;
            $motivo = $propia ? 'cierre_masivo_usuario' : 'cierre_masivo_administrador';

            $uuids = $this->consultaTitular($titular, $empresaId)->where('estado', EstadoSesion::Activa->value)
                ->when($excepto !== null, fn ($q) => $q->where('uuid', '<>', $excepto))
                ->lockForUpdate()->pluck('uuid')->all();

            $cerradas = $this->marcar($uuids, $estado, $motivo, $actor->id, $titular->id);

            $this->eliminarSesionesWeb($titular, null, $excepto);
            $titular->tokensPersonales()
                ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
                ->when($excepto !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('uuid')->orWhere('uuid', '<>', $excepto)))
                ->delete();

            $this->auditoria->registrar('seguridad.sesion.cierre_masivo', $titular, null, null, [
                'sesiones_cerradas' => $cerradas, 'excepto_actual' => $excepto !== null, 'motivo' => $motivo,
            ]);

            return $cerradas;
        });
    }

    /** Elimina el registro de UNA sesión cerrada del historial. Las activas no se eliminan. */
    public function eliminar(User $titular, string $uuid, User $actor, ?int $empresaId): void
    {
        DB::transaction(function () use ($titular, $uuid, $actor, $empresaId): void {
            $fila = $this->consultaTitular($titular, $empresaId)->where('uuid', $uuid)->lockForUpdate()->first(['id', 'tipo', 'estado']);

            if ($fila === null) {
                throw new ExcepcionApi(404, 'sesion_no_encontrada', 'La sesión no existe.');
            }

            if ($fila->estado === EstadoSesion::Activa->value) {
                throw new ExcepcionApi(409, 'sesion_activa', 'Una sesión activa no se puede eliminar; ciérrela primero.');
            }

            DB::table('historial_sesiones')->where('id', $fila->id)->delete();

            $this->auditoria->registrar('seguridad.sesion.registro_eliminado', $titular, null, null, [
                'sesion_uuid' => $uuid, 'tipo' => $fila->tipo, 'estado' => $fila->estado, 'por_titular' => $actor->id === $titular->id,
            ]);
        });
    }

    /** Elimina todos los registros cerrados del titular (en la empresa, si se indica). */
    public function eliminarCerradas(User $titular, User $actor, ?int $empresaId): int
    {
        return DB::transaction(function () use ($titular, $actor, $empresaId): int {
            $eliminadas = $this->consultaTitular($titular, $empresaId)->where('estado', '<>', EstadoSesion::Activa->value)->delete();

            $this->auditoria->registrar('seguridad.sesion.registros_eliminados', $titular, null, null, [
                'eliminados' => $eliminadas, 'por_titular' => $actor->id === $titular->id,
            ]);

            return $eliminadas;
        });
    }

    /**
     * Revocación total para bajas/bloqueos (dentro de la transacción del llamador): tokens (de la
     * empresa o de todas) y TODAS las sesiones web; rota remember_token para invalidar «recordarme».
     *
     * @return array{tokens: int, sesiones_web: int}
     */
    public function revocarTodo(User $usuario, ?int $empresaTokens, string $motivo, ?int $actorId): array
    {
        $tokens = $usuario->tokensPersonales()->when($empresaTokens !== null, fn ($q) => $q->where('empresa_id', $empresaTokens));
        $uuidsApp = (clone $tokens)->whereNotNull('uuid')->pluck('uuid')->map(fn ($u) => (string) $u)->all();
        $this->marcar($uuidsApp, EstadoSesion::Revocada, $motivo, $actorId, $usuario->id);
        $totalTokens = $tokens->delete();

        $uuidsWeb = DB::table('historial_sesiones')->where('usuario_id', $usuario->id)->where('tipo', TipoSesion::Web->value)
            ->where('estado', EstadoSesion::Activa->value)->pluck('uuid')->all();
        $this->marcar($uuidsWeb, EstadoSesion::Revocada, $motivo, $actorId, $usuario->id);
        $web = DB::table('sessions')->where('user_id', $usuario->id)->delete();
        self::rotarRecordarme($usuario->id);

        return ['tokens' => $totalTokens, 'sesiones_web' => $web];
    }

    // ---------------------------------------------------------------- internos

    /**
     * Sesiones web del usuario en la tabla sessions, indexadas por uuid de historial.
     *
     * @return array<string, stdClass> cada fila: id, ip_address, user_agent, last_activity, expirada
     */
    private function sesionesWeb(int $usuarioId): array
    {
        $limite = now()->getTimestamp() - self::vidaSesionSegundos();
        $resultado = [];

        foreach (DB::table('sessions')->where('user_id', $usuarioId)->get(['id', 'ip_address', 'user_agent', 'payload', 'last_activity']) as $fila) {
            $uuid = self::uuidDePayload((string) $fila->payload) ?? self::uuidDerivado((string) $fila->id);
            $fila->expirada = (int) $fila->last_activity < $limite;
            unset($fila->payload);
            $resultado[$uuid] = $fila;
        }

        return $resultado;
    }

    /**
     * Borra filas de sessions del titular: las de los uuid indicados, o todas excepto $excepto.
     *
     * @param  list<string>|null  $uuids
     */
    private function eliminarSesionesWeb(User $titular, ?array $uuids, ?string $excepto = null): void
    {
        $ids = [];

        foreach ($this->sesionesWeb($titular->id) as $uuid => $fila) {
            if (($uuids === null && $uuid !== $excepto) || ($uuids !== null && in_array($uuid, $uuids, true))) {
                $ids[] = $fila->id;
            }
        }

        if ($ids !== []) {
            DB::table('sessions')->whereIn('id', $ids)->delete();
        }

        // Una cookie «recordarme» crearía una sesión nueva sin contraseña: se invalida.
        self::rotarRecordarme($titular->id);
    }

    /**
     * @return Builder
     */
    private function consultaTitular(User $titular, ?int $empresaId, ?string $alias = null)
    {
        $col = static fn (string $c) => $alias === null ? $c : "{$alias}.{$c}";

        return DB::table('historial_sesiones'.($alias === null ? '' : " as {$alias}"))
            ->where($col('usuario_id'), $titular->id)
            ->when($empresaId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull($col('empresa_id'))->orWhere($col('empresa_id'), $empresaId)));
    }

    private static function rotarRecordarme(int $usuarioId): void
    {
        DB::table('users')->where('id', $usuarioId)->update(['remember_token' => Str::random(60)]);
    }

    private static function uuidDePayload(string $payload): ?string
    {
        $datos = base64_decode($payload, true);

        if ($datos === false) {
            return null;
        }

        try {
            if (config('session.encrypt')) {
                $datos = (string) Crypt::decrypt($datos, false);
            }

            $arreglo = config('session.serialization') === 'json'
                ? json_decode($datos, true)
                : @unserialize($datos, ['allowed_classes' => false]);
        } catch (Throwable) {
            return null;
        }

        $uuid = is_array($arreglo) ? ($arreglo[self::CLAVE_SESION] ?? null) : null;

        return is_string($uuid) && Str::isUuid($uuid) ? $uuid : null;
    }

    /** uuid estable y no reversible para sesiones web sin registro propio. */
    public static function uuidDerivado(string $idSesion): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'corelana:sesion:'.hash_hmac('sha256', $idSesion, (string) config('app.key')))->toString();
    }

    private static function vidaSesionSegundos(): int
    {
        return max(1, (int) config('session.lifetime', 120)) * 60;
    }

    private static function fecha(mixed $valor): ?CarbonImmutable
    {
        return $valor === null ? null : CarbonImmutable::parse((string) $valor);
    }
}
