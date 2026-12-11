<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Contratos\ConsultaExposicionCliente;
use App\Dominios\Originacion\Datos\Verificacion;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Enums\ResultadoVerificacion;
use App\Dominios\Originacion\Enums\TipoVerificacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\EstudioSocioeconomico;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VerificacionSolicitud;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Servicios\ConflictosDeInteres;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Verificaciones de originación (en captura, antes de aprobar y al marcar lista):
 *
 *  - bloqueos (titular y avales, VerificadorBloqueos de Personas) ............ rechaza
 *  - conflicto de interés (ejecutivo/gestor/capturista/analista/aprobador
 *    no puede ser titular ni aval; ConflictosDeInteres de Personas) .......... rechaza
 *  - rangos del producto (monto/plazo/frecuencia/gracia/primer pago) ........ rechaza
 *  - elegibilidad del cliente (edad, ciclo, antigüedad, ingreso, segmento) .. observa
 *  - exposición (créditos activos y saldo vs política, ConsultaExposicionCliente) observa
 *  - garantías (producto con garantía sin garantía vigente; solo aprobación) observa
 *  - capacidad de pago (última evaluación no cumple; solo aprobación) ....... observa
 *
 * "observa" = incumplimiento que solo puede superarse con una excepción de política autorizada.
 */
final class VerificadorSolicitud
{
    public function __construct(
        private readonly VerificadorBloqueos $bloqueos,
        private readonly ConflictosDeInteres $conflictos,
        private readonly SimuladorOriginacion $simulador,
        private readonly ConsultaExposicionCliente $exposicion,
    ) {}

    /**
     * Datos de simulación de la solicitud con los datos del cliente para la elegibilidad.
     */
    public function datosSimulacion(SolicitudCredito $s, ?BigDecimal $monto = null, ?int $plazo = null, ?Frecuencia $frecuencia = null, ?DateTimeImmutable $desembolso = null, ?DateTimeImmutable $primerPago = null, ?int $gracia = null): SolicitudSimulacion
    {
        /** @var Cliente $cliente */
        $cliente = Cliente::query()->with('persona.fisica')->findOrFail($s->cliente_id);
        $fisica = $cliente->persona->fisica;
        $estudio = $s->exists ? EstudioSocioeconomico::query()->where('solicitud_credito_id', $s->id)->first() : null;

        $ingreso = $estudio !== null
            ? $estudio->ingreso_principal_mensual->plus($estudio->otros_ingresos_mensuales)
            : $fisica?->ingresos_mensuales;

        $desembolso ??= DateTimeImmutable::createFromInterface($s->fecha_desembolso_estimada);
        $primerPagoSolicitud = $s->fecha_primer_pago_estimada === null ? null : DateTimeImmutable::createFromInterface($s->fecha_primer_pago_estimada);

        return new SolicitudSimulacion(
            monto: $monto ?? $s->monto_solicitado,
            plazo: $plazo ?? $s->plazo,
            frecuencia: $frecuencia ?? $s->frecuencia,
            fechaDesembolso: $desembolso,
            fechaPrimerPago: $primerPago ?? ($monto === null ? $primerPagoSolicitud : null),
            periodosGracia: $gracia ?? $s->periodos_gracia,
            ciclo: $cliente->ciclo,
            segmento: $cliente->segmento,
            sucursalUuid: $s->sucursal()->value('uuid'),
            edad: $fisica?->fecha_nacimiento === null ? null : (int) $fisica->fecha_nacimiento->diffInYears($desembolso),
            antiguedadMeses: $cliente->alta_en === null ? null : (int) $cliente->alta_en->diffInMonths($desembolso),
            ingresoMensual: $ingreso,
        );
    }

    /**
     * @param  list<User>  $usuarios  Usuarios que operan (además de los participantes de la solicitud)
     * @return list<Verificacion>
     */
    public function verificar(SolicitudCredito $s, VersionProducto $v, MomentoVerificacion $momento, array $usuarios = [], ?SolicitudSimulacion $datos = null): array
    {
        $datos ??= $this->datosSimulacion($s);
        $titular = $s->persona_id;
        $avales = $s->exists
            ? AvalSolicitud::query()->where('solicitud_credito_id', $s->id)->where('vigente', true)->pluck('persona_id')->map(fn ($id) => (int) $id)->values()->all()
            : [];
        $avales = array_values($avales);

        $resultado = [];

        foreach ([$titular, ...$avales] as $personaId) {
            $aplicables = $this->bloqueos->verificar($personaId, OperacionBloqueo::Originacion->value);
            $esTitular = $personaId === $titular;
            $resultado[] = $aplicables === []
                ? new Verificacion(TipoVerificacion::Bloqueos, ResultadoVerificacion::Aprobada, $personaId, [], ['rol' => $esTitular ? 'titular' : 'aval'])
                : new Verificacion(TipoVerificacion::Bloqueos, ResultadoVerificacion::Rechazada, $personaId,
                    [($esTitular ? 'El solicitante' : 'Un aval').' tiene un bloqueo vigente para originación.'],
                    ['rol' => $esTitular ? 'titular' : 'aval', 'bloqueos' => array_map(fn ($b) => ['tipo' => $b->tipo, 'alcance' => $b->alcance, 'de_otra_empresa' => $b->deOtraEmpresa], $aplicables)]);
        }

        $resultado[] = $this->conflictoInteres($s, $titular, $avales, $usuarios);

        $errores = $this->simulador->errores($v, $datos);
        $rangos = array_filter($errores, fn ($k) => ! str_starts_with((string) $k, 'cliente.'), ARRAY_FILTER_USE_KEY);
        $eleg = array_filter($errores, fn ($k) => str_starts_with((string) $k, 'cliente.'), ARRAY_FILTER_USE_KEY);
        $resultado[] = new Verificacion(TipoVerificacion::RangosProducto, $rangos === [] ? ResultadoVerificacion::Aprobada : ResultadoVerificacion::Rechazada, $titular, self::aplanar($rangos), ['campos' => array_keys($rangos)]);
        $resultado[] = new Verificacion(TipoVerificacion::Elegibilidad, $eleg === [] ? ResultadoVerificacion::Aprobada : ResultadoVerificacion::Observada, $titular, self::aplanar($eleg), ['campos' => array_keys($eleg)]);

        $resultado[] = $this->exposicion($s, $v, $datos->monto, $titular);

        if ($momento !== MomentoVerificacion::Captura) {
            $resultado[] = $this->garantias($s, $v, $titular);
            $resultado[] = $this->capacidad($s, $titular);
        }

        return $resultado;
    }

    /**
     * Persiste los resultados. Si se llama fuera de transacción quedan confirmados aunque
     * la operación luego se rechace (rastro de verificaciones fallidas).
     *
     * @param  list<Verificacion>  $verificaciones
     */
    public function registrar(array $verificaciones, ?int $solicitudId, int $clienteId, MomentoVerificacion $momento, ?int $usuarioId): void
    {
        DB::transaction(function () use ($verificaciones, $solicitudId, $clienteId, $momento, $usuarioId) {
            $ahora = Carbon::now();
            foreach ($verificaciones as $v) {
                VerificacionSolicitud::create([
                    'solicitud_credito_id' => $solicitudId,
                    'cliente_id' => $clienteId,
                    'persona_id' => $v->personaId,
                    'tipo' => $v->tipo,
                    'momento' => $momento,
                    'resultado' => $v->resultado,
                    'detalle' => ['mensajes' => $v->mensajes] + $v->detalle,
                    'usuario_id' => $usuarioId,
                    'verificado_en' => $ahora,
                ]);
            }
        });
    }

    /**
     * Lanza 422 si alguna verificación rechaza.
     *
     * @param  list<Verificacion>  $verificaciones
     */
    public static function exigirSinRechazos(array $verificaciones): void
    {
        $errores = [];
        foreach ($verificaciones as $v) {
            if ($v->rechaza()) {
                $errores[$v->tipo->value] = array_values(array_unique([...($errores[$v->tipo->value] ?? []), ...$v->mensajes]));
            }
        }

        if ($errores !== []) {
            $codigo = isset($errores[TipoVerificacion::Bloqueos->value]) ? 'persona_bloqueada'
                : (isset($errores[TipoVerificacion::ConflictoInteres->value]) ? 'conflicto_interes' : 'verificacion_rechazada');

            throw ErrorOriginacion::validacion($errores, 'La solicitud no supera las verificaciones de originación.', $codigo);
        }
    }

    /**
     * @param  list<int>  $avales
     * @param  list<User>  $usuarios
     */
    private function conflictoInteres(SolicitudCredito $s, int $titular, array $avales, array $usuarios): Verificacion
    {
        $ids = array_values(array_unique([...$s->participantes(), ...array_map(fn (User $u) => $u->id, $usuarios)]));
        $mensajes = [];
        foreach (User::query()->whereIn('id', $ids)->get() as $u) {
            foreach ([$titular, ...$avales] as $personaId) {
                if ($this->conflictos->usuarioEsTitular($u, $personaId)) {
                    $mensajes[] = $personaId === $titular
                        ? 'Un usuario que interviene en la originación es el propio solicitante.'
                        : 'Un usuario que interviene en la originación es aval de la solicitud.';
                }
            }
        }
        $mensajes = array_values(array_unique($mensajes));

        return new Verificacion(TipoVerificacion::ConflictoInteres, $mensajes === [] ? ResultadoVerificacion::Aprobada : ResultadoVerificacion::Rechazada, $titular, $mensajes);
    }

    private function exposicion(SolicitudCredito $s, VersionProducto $v, BigDecimal $monto, int $titular): Verificacion
    {
        $p = $v->politica;
        $activos = $this->exposicion->creditosActivos($s->cliente_id);
        $saldo = $this->exposicion->exposicion($s->cliente_id);
        $mensajes = [];

        if ($p?->max_creditos_activos !== null && $activos >= $p->max_creditos_activos) {
            $mensajes[] = "El cliente tiene {$activos} crédito(s) activo(s); la política permite {$p->max_creditos_activos}.";
        }
        if ($p?->max_exposicion !== null && $saldo->plus($monto)->isGreaterThan($p->max_exposicion)) {
            $mensajes[] = 'La exposición del cliente más el monto solicitado excede la exposición máxima de la política ('.Decimal::texto($p->max_exposicion).').';
        }

        return new Verificacion(TipoVerificacion::Exposicion, $mensajes === [] ? ResultadoVerificacion::Aprobada : ResultadoVerificacion::Observada, $titular, $mensajes,
            ['creditos_activos' => $activos, 'exposicion' => Decimal::texto($saldo)]);
    }

    private function garantias(SolicitudCredito $s, VersionProducto $v, int $titular): Verificacion
    {
        $requiere = (bool) $v->producto->con_garantia;
        $tiene = $s->garantias()->where('vigente', true)->exists();
        $falla = $requiere && ! $tiene;

        return new Verificacion(TipoVerificacion::Garantias, $falla ? ResultadoVerificacion::Observada : ResultadoVerificacion::Aprobada, $titular,
            $falla ? ['El producto requiere garantía y la solicitud no tiene garantías vigentes.'] : []);
    }

    private function capacidad(SolicitudCredito $s, int $titular): Verificacion
    {
        $evaluacion = $s->evaluacionVigente();
        if ($evaluacion === null) {
            return new Verificacion(TipoVerificacion::CapacidadPago, ResultadoVerificacion::Rechazada, $titular, ['La solicitud no tiene evaluación crediticia.']);
        }

        return new Verificacion(TipoVerificacion::CapacidadPago, $evaluacion->cumple_capacidad ? ResultadoVerificacion::Aprobada : ResultadoVerificacion::Observada, $titular,
            $evaluacion->cumple_capacidad ? [] : ['La cuota excede la capacidad de pago calculada en la evaluación '.$evaluacion->numero.'.'],
            ['evaluacion_uuid' => $evaluacion->uuid]);
    }

    /**
     * @param  array<string, list<string>>  $errores
     * @return list<string>
     */
    private static function aplanar(array $errores): array
    {
        return array_merge(...array_values($errores) ?: [[]]);
    }
}
