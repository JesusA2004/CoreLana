<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Contratos\ProveedorSms;
use App\Dominios\Comunicaciones\Datos\ContenidoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Datos\PlantillaResuelta;
use App\Dominios\Comunicaciones\Datos\ResultadoNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Enums\EstadoEnvio;
use App\Dominios\Comunicaciones\Enums\MotivoDescarte;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Trabajos\EnviarNotificacion;
use App\Dominios\Personas\Modelos\Persona;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Despachador único de notificaciones del sistema.
 *
 *   app(ServicioNotificaciones::class)->notificar(
 *       DestinatarioNotificacion::persona($personaId),
 *       'recibo_pago',                         // clave de plantilla o ContenidoNotificacion
 *       ['pago' => ['monto' => '$1,250.00']],  // datos para marcadores de la lista blanca
 *       [CanalNotificacion::Email, CanalNotificacion::Push],
 *       'pagos.pago_aplicado:'.$pagoUuid,      // clave de idempotencia del hecho de negocio
 *   );
 *
 * Resuelve usuario/persona, preferencias, consentimiento y horario de silencio; crea la
 * notificación y un envío por canal en una transacción y encola la entrega (cola
 * "notificaciones", después del commit). La misma clave + destinatario nunca envía dos veces.
 */
final class ServicioNotificaciones
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ResolutorPlantillas $plantillas,
        private readonly RenderizadorPlantillas $renderizador,
        private readonly ServicioPreferencias $preferencias,
        private readonly VerificadorConsentimiento $consentimientos,
        private readonly ConfiguracionComunicaciones $configuracion,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  valores para marcadores (anidados: ['cliente' => ['nombre' => ...]])
     * @param  list<CanalNotificacion>  $canales
     * @param  array<string, scalar|null>  $enlace  carga de enlace profundo para la app (sin PII)
     *
     * @throws ErrorComunicaciones si no hay plantilla o el destinatario no pertenece a la empresa
     */
    public function notificar(
        DestinatarioNotificacion $destinatario,
        string|ContenidoNotificacion $mensaje,
        array $datos,
        array $canales,
        string $claveIdempotencia,
        PrioridadNotificacion $prioridad = PrioridadNotificacion::Normal,
        array $enlace = [],
        ?string $origen = null,
        ?int $programacionId = null,
    ): ResultadoNotificacion {
        $empresaId = $this->contexto->idRequerido();
        $ahora = CarbonImmutable::now();
        [$usuario, $persona] = $this->resolverDestinatario($empresaId, $destinatario);

        $canales = array_values(array_unique($canales, SORT_REGULAR));
        if ($canales === []) {
            throw new ErrorComunicaciones('Debe indicar al menos un canal.');
        }

        /** @var array<string, PlantillaResuelta|null> $contenidos */
        $contenidos = [];
        foreach ($canales as $canal) {
            $contenidos[$canal->value] = $mensaje instanceof ContenidoNotificacion
                ? new PlantillaResuelta('literal', $mensaje->categoria, $canal === CanalNotificacion::Email ? ($mensaje->asunto ?? $mensaje->titulo) : $mensaje->titulo, $mensaje->cuerpo, null, 'literal')
                : $this->plantillas->resolver($mensaje, $canal);
        }

        $base = collect($contenidos)->filter()->first();
        if (! $base instanceof PlantillaResuelta) {
            throw new ErrorComunicaciones('No existe plantilla para la clave indicada.');
        }
        $categoria = $base->categoria;

        $datos = $this->enriquecer($empresaId, $datos, $usuario, $persona);
        $empresaNombre = $this->configuracion->nombreEmpresa($empresaId);

        $renderizados = [];
        foreach ($contenidos as $canal => $contenido) {
            if ($contenido !== null) {
                $renderizados[$canal] = [
                    'asunto' => $this->renderizador->texto($contenido->asunto ?? $empresaNombre, $datos) ?: $empresaNombre,
                    'cuerpo' => $this->renderizador->texto($contenido->cuerpo, $datos),
                ];
            }
        }

        $principal = $renderizados['in_app'] ?? $renderizados['push'] ?? array_values($renderizados)[0]
            ?? ['asunto' => $empresaNombre, 'cuerpo' => ''];
        $clave = $this->claveNotificacion($claveIdempotencia, $usuario, $persona);
        $zona = $this->configuracion->zonaHoraria($empresaId);
        $diferido = $this->preferencias->diferirHasta($empresaId, $usuario?->id, $ahora);

        return DB::transaction(function () use ($empresaId, $usuario, $persona, $categoria, $prioridad, $principal, $enlace, $mensaje, $clave, $origen, $programacionId, $ahora, $zona, $canales, $contenidos, $renderizados, $diferido): ResultadoNotificacion {
            $notificacion = Notificacion::query()->createOrFirst(['clave_idempotencia' => $clave], [
                'usuario_id' => $usuario?->id,
                'persona_id' => $persona?->id,
                'categoria' => $categoria,
                'prioridad' => $prioridad,
                'titulo' => mb_substr($principal['asunto'], 0, 200),
                'cuerpo' => $principal['cuerpo'],
                'datos' => $enlace === [] ? null : $enlace,
                'plantilla_clave' => is_string($mensaje) ? $mensaje : null,
                'visible_en_bandeja' => false,
                'origen' => $origen !== null ? mb_substr($origen, 0, 60) : null,
                'programacion_id' => $programacionId,
                'fecha_local' => $ahora->setTimezone($zona)->toDateString(),
            ]);

            if (! $notificacion->wasRecentlyCreated) {
                $estados = EnvioNotificacion::query()->where('notificacion_id', $notificacion->id)->orderBy('id')->get()
                    ->mapWithKeys(fn (EnvioNotificacion $e) => [$e->canal->value => $e->estado->value])->all();

                return new ResultadoNotificacion($notificacion, true, $estados);
            }

            $estados = [];
            $visible = false;
            foreach ($canales as $canal) {
                $motivo = $this->motivoDescarte($canal, $categoria, $usuario, $persona, $contenidos[$canal->value] ?? null, $ahora);
                $render = $renderizados[$canal->value] ?? ['asunto' => $principal['asunto'], 'cuerpo' => $principal['cuerpo']];
                $estado = match (true) {
                    $motivo !== null => EstadoEnvio::Descartado,
                    $canal === CanalNotificacion::InApp => EstadoEnvio::Enviado,
                    default => EstadoEnvio::Pendiente,
                };
                $programado = $estado === EstadoEnvio::Pendiente && $canal->interrumpe() && $categoria->respetaSilencio() ? $diferido : null;

                $envio = EnvioNotificacion::query()->create([
                    'notificacion_id' => $notificacion->id,
                    'canal' => $canal,
                    'proveedor' => self::proveedor($canal),
                    'estado' => $estado,
                    'asunto' => mb_substr($render['asunto'], 0, 200),
                    'cuerpo' => $render['cuerpo'],
                    'motivo_descarte' => $motivo?->value,
                    'clave_idempotencia' => mb_substr($clave.'|'.$canal->value, 0, 220),
                    'programado_para' => $programado,
                    'enviado_en' => $estado === EstadoEnvio::Enviado ? $ahora : null,
                    'destino_enmascarado' => $canal === CanalNotificacion::InApp ? 'bandeja' : null,
                ]);

                if ($canal === CanalNotificacion::InApp && $estado === EstadoEnvio::Enviado) {
                    $visible = true;
                }

                if ($estado === EstadoEnvio::Pendiente) {
                    $trabajo = EnviarNotificacion::dispatch($empresaId, $envio->id);
                    if ($programado !== null) {
                        $trabajo->delay($programado);
                    }
                }

                $estados[$canal->value] = $estado->value;
            }

            if ($visible) {
                $notificacion->forceFill(['visible_en_bandeja' => true])->save();
            }

            return new ResultadoNotificacion($notificacion, false, $estados);
        });
    }

    public static function proveedor(CanalNotificacion $canal): string
    {
        return match ($canal) {
            CanalNotificacion::Push => 'fcm',
            CanalNotificacion::Email => 'smtp',
            CanalNotificacion::Sms => app(ProveedorSms::class)->nombre(),
            CanalNotificacion::InApp => 'interno',
        };
    }

    /**
     * @return array{0: User|null, 1: Persona|null}
     */
    private function resolverDestinatario(int $empresaId, DestinatarioNotificacion $destinatario): array
    {
        $usuario = null;
        $persona = null;

        if ($destinatario->usuarioId !== null) {
            $usuario = User::query()->find($destinatario->usuarioId);
            if (! $usuario instanceof User || ! $this->perteneceAEmpresa($usuario, $empresaId)) {
                throw new ErrorComunicaciones('El usuario destinatario no pertenece a la empresa.');
            }
            if ($usuario->persona_id !== null) {
                $persona = Persona::query()->find($usuario->persona_id);
            }
        } else {
            // AlcanceEmpresa: una persona de otra empresa no se encuentra (falla cerrado).
            $persona = Persona::query()->find($destinatario->personaId);
            if (! $persona instanceof Persona) {
                throw new ErrorComunicaciones('La persona destinataria no existe en la empresa.');
            }
            $usuario = User::query()->where('persona_id', $persona->id)->where('tipo_usuario', 'cliente')->where('empresa_id', $empresaId)->first();
        }

        return [$usuario, $persona];
    }

    private function perteneceAEmpresa(User $usuario, int $empresaId): bool
    {
        if ($usuario->tipo_usuario === 'cliente') {
            return (int) $usuario->empresa_id === $empresaId;
        }

        return DB::table('asignaciones_organizacionales')
            ->where('usuario_id', $usuario->id)->where('empresa_id', $empresaId)->where('activa', true)->exists();
    }

    private function motivoDescarte(CanalNotificacion $canal, CategoriaNotificacion $categoria, ?User $usuario, ?Persona $persona, ?PlantillaResuelta $contenido, CarbonImmutable $ahora): ?MotivoDescarte
    {
        if ($contenido === null) {
            return MotivoDescarte::SinPlantilla;
        }

        if ($canal->requiereUsuario() && $usuario === null) {
            return MotivoDescarte::SinUsuario;
        }

        if ($usuario !== null && ! $this->preferencias->habilitado($usuario->id, $categoria, $canal)) {
            return MotivoDescarte::Preferencia;
        }

        $consentimiento = $categoria->consentimientoRequerido();
        // Solo aplica a personas (clientes); un usuario interno sin persona no requiere consentimiento.
        if ($consentimiento !== null && $persona !== null && ! $this->consentimientos->vigente($persona->id, $consentimiento, $ahora)) {
            return MotivoDescarte::SinConsentimiento;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function enriquecer(int $empresaId, array $datos, ?User $usuario, ?Persona $persona): array
    {
        $datos['empresa']['nombre'] ??= $this->configuracion->nombreEmpresa($empresaId);
        if ($usuario !== null) {
            $datos['usuario']['nombre'] ??= $usuario->name;
        }
        if ($persona !== null) {
            $datos['cliente']['nombre'] ??= $persona->nombre_completo;
        }

        return $datos;
    }

    private function claveNotificacion(string $clave, ?User $usuario, ?Persona $persona): string
    {
        $destinatario = $persona !== null ? 'p'.$persona->id : 'u'.$usuario?->id;
        $completa = $clave.'|'.$destinatario;

        return mb_strlen($completa) <= 200 ? $completa : 'h:'.hash('sha256', $completa);
    }
}
