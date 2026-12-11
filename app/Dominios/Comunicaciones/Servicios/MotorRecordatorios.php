<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\CuotaParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\EstadoEjecucion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\EjecucionRecordatorio;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use App\Dominios\Comunicaciones\Trabajos\ProcesarEjecucionRecordatorio;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Motor de recordatorios programables.
 *
 *  evaluar(): (cada minuto, comando corelana:recordatorios:ejecutar) por empresa activa,
 *    calcula la ocurrencia pendiente de cada programación y la RECLAMA insertando en
 *    ejecuciones_recordatorio (UNIQUE programación + instante programado). Solo quien
 *    inserta encola el procesamiento: correr el comando dos veces o en varios servidores
 *    no duplica.
 *  ejecutar(): recorre la audiencia (ConsultaCuotasParaRecordatorio, perezosa), aplica
 *    filtro defensivo, consentimiento y límite diario por cliente, y despacha con clave
 *    de idempotencia programación + cuota + fecha (un reproceso tampoco duplica).
 */
final class MotorRecordatorios
{
    private const LOTE_CONTADORES = 500;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly PlanificadorRecordatorios $planificador,
        private readonly ConfiguracionComunicaciones $configuracion,
        private readonly ConsultaCuotasParaRecordatorio $consulta,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ResolutorPlantillas $plantillas,
        private readonly VerificadorConsentimiento $consentimientos,
    ) {}

    /**
     * @return int corridas reclamadas
     */
    public function evaluar(CarbonImmutable $ahora, ?int $soloEmpresaId = null): int
    {
        $empresas = DB::table('empresas')->where('estado', 'activa')
            ->when($soloEmpresaId !== null, fn ($q) => $q->where('id', $soloEmpresaId))
            ->orderBy('id')->pluck('id');

        $reclamadas = 0;
        foreach ($empresas as $empresaId) {
            $reclamadas += $this->contexto->ejecutarEn((int) $empresaId, fn (): int => $this->evaluarEmpresa((int) $empresaId, $ahora));
        }

        return $reclamadas;
    }

    private function evaluarEmpresa(int $empresaId, CarbonImmutable $ahora): int
    {
        $zona = $this->configuracion->zonaHoraria($empresaId);
        $reclamadas = 0;

        $programaciones = ProgramacionRecordatorio::query()->where('activa', true)->whereNull('pausada_en')->orderBy('id')->get();
        foreach ($programaciones as $programacion) {
            $ocurrencia = $this->planificador->ocurrenciaPendiente($programacion, $ahora, $zona);
            if ($ocurrencia === null) {
                continue;
            }

            $fila = DB::selectOne(
                "INSERT INTO ejecuciones_recordatorio (uuid, empresa_id, programacion_id, programada_para, es_prueba, estado, iniciada_en, created_at, updated_at)
                 VALUES (?, ?, ?, ?, false, 'en_proceso', ?, ?, ?)
                 ON CONFLICT (programacion_id, programada_para) WHERE NOT es_prueba DO NOTHING
                 RETURNING id",
                [(string) Str::uuid7(), $empresaId, $programacion->id, $ocurrencia, $ahora, $ahora, $ahora]
            );

            if ($fila === null) {
                continue;
            }

            ProcesarEjecucionRecordatorio::dispatch($empresaId, (int) $fila->id);
            $reclamadas++;
        }

        return $reclamadas;
    }

    public function ejecutar(int $ejecucionId): void
    {
        $ejecucion = EjecucionRecordatorio::query()->find($ejecucionId);
        if ($ejecucion === null || $ejecucion->estado !== EstadoEjecucion::EnProceso) {
            return;
        }

        $programacion = ProgramacionRecordatorio::query()->findOrFail($ejecucion->programacion_id);
        $zona = $this->configuracion->zonaHoraria($ejecucion->empresa_id);
        $fecha = $ejecucion->programada_para->setTimezone($zona)->startOfDay();
        $filtro = FiltroAudienciaRecordatorio::desdeArreglo($programacion->audiencia);
        $canales = array_map(fn (string $c) => CanalNotificacion::from($c), $programacion->canales);
        $consentimiento = $this->plantillas->resolver($programacion->plantilla_clave, $canales[0])?->categoria->consentimientoRequerido();

        $cuenta = ['candidatos' => 0, 'encoladas' => 0, 'duplicadas' => 0, 'omitidas_filtro' => 0, 'omitidas_limite' => 0, 'omitidas_consentimiento' => 0, 'errores' => 0];
        /** @var array<int, int> $enviadasPorPersona */
        $enviadasPorPersona = [];
        /** @var array<int, bool> $consentimientoPorPersona */
        $consentimientoPorPersona = [];

        try {
            foreach ($this->consulta->cuotas($filtro, $fecha) as $cuota) {
                $cuenta['candidatos']++;

                if (! $filtro->admite($cuota, $fecha)) {
                    $cuenta['omitidas_filtro']++;
                } elseif ($consentimiento !== null && ! ($consentimientoPorPersona[$cuota->personaId] ??= $this->consentimientos->vigente($cuota->personaId, $consentimiento))) {
                    $cuenta['omitidas_consentimiento']++;
                } else {
                    $enviadasPorPersona[$cuota->personaId] ??= Notificacion::query()
                        ->where('programacion_id', $programacion->id)
                        ->where('persona_id', $cuota->personaId)
                        ->where('fecha_local', $fecha->toDateString())
                        ->count();

                    $clave = "recordatorio:{$programacion->uuid}:{$cuota->cuotaUuid}:{$fecha->toDateString()}";
                    if ($enviadasPorPersona[$cuota->personaId] >= $programacion->limite_por_cliente_dia) {
                        $cuenta['omitidas_limite']++;
                    } else {
                        try {
                            $resultado = $this->notificaciones->notificar(
                                DestinatarioNotificacion::persona($cuota->personaId),
                                $programacion->plantilla_clave,
                                self::datosCuota($cuota),
                                $canales,
                                $clave,
                                enlace: ['pantalla' => 'credito', 'credito_uuid' => $cuota->creditoUuid, 'cuota_uuid' => $cuota->cuotaUuid],
                                origen: 'programacion:'.$programacion->uuid,
                                programacionId: $programacion->id,
                            );
                            $resultado->duplicada ? $cuenta['duplicadas']++ : $cuenta['encoladas']++;
                            if (! $resultado->duplicada) {
                                $enviadasPorPersona[$cuota->personaId]++;
                            }
                        } catch (ErrorComunicaciones) {
                            $cuenta['errores']++;
                        }
                    }
                }

                if ($cuenta['candidatos'] % self::LOTE_CONTADORES === 0) {
                    $ejecucion->forceFill($cuenta)->save();
                }
            }
        } catch (Throwable $e) {
            $ejecucion->forceFill($cuenta + ['estado' => EstadoEjecucion::Fallida, 'finalizada_en' => CarbonImmutable::now(), 'detalle' => mb_substr($e->getMessage(), 0, 1000)])->save();

            throw $e;
        }

        $ejecucion->forceFill($cuenta + ['estado' => EstadoEjecucion::Completada, 'finalizada_en' => CarbonImmutable::now()])->save();
        $programacion->forceFill(['ultima_ejecucion_en' => CarbonImmutable::now()])->save();
    }

    /**
     * Envío de prueba al propio usuario con datos de ejemplo (no toca la audiencia).
     */
    public function probar(ProgramacionRecordatorio $programacion, User $usuario): EjecucionRecordatorio
    {
        $ahora = CarbonImmutable::now();
        $ejecucion = EjecucionRecordatorio::query()->create([
            'programacion_id' => $programacion->id,
            'programada_para' => $ahora,
            'es_prueba' => true,
            'estado' => EstadoEjecucion::EnProceso,
            'iniciada_en' => $ahora,
            'solicitada_por' => $usuario->id,
        ]);

        $resultado = $this->notificaciones->notificar(
            DestinatarioNotificacion::usuario($usuario->id),
            $programacion->plantilla_clave,
            CatalogoMarcadores::datosEjemplo(),
            array_map(fn (string $c) => CanalNotificacion::from($c), $programacion->canales),
            'prueba:'.$programacion->uuid.':'.$ejecucion->uuid,
            origen: 'prueba:'.$programacion->uuid,
        );

        $ejecucion->forceFill([
            'estado' => EstadoEjecucion::Completada,
            'finalizada_en' => CarbonImmutable::now(),
            'candidatos' => 1,
            'encoladas' => 1,
            'detalle' => mb_substr((string) json_encode($resultado->estadosPorCanal), 0, 1000),
        ])->save();

        return $ejecucion;
    }

    /**
     * @return array<string, mixed>
     */
    public static function datosCuota(CuotaParaRecordatorio $c): array
    {
        return [
            'cliente' => ['nombre' => $c->clienteNombre],
            'credito' => ['folio' => $c->creditoFolio],
            'cuota' => [
                'numero' => $c->numeroCuota !== null ? (string) $c->numeroCuota : '',
                'monto' => FormatoMensajes::moneda($c->monto),
                'fecha' => FormatoMensajes::fecha($c->fechaVencimiento),
                'dias_atraso' => (string) $c->diasAtraso,
            ],
            'referencia_pago' => $c->referenciaPago ?? '',
            'cuenta_deposito' => ['clabe_enmascarada' => $c->clabeEnmascarada ?? '', 'banco' => $c->bancoDeposito ?? ''],
        ];
    }
}
