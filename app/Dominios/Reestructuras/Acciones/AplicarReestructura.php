<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Creditos\Datos\DatosCastigo;
use App\Dominios\Creditos\Datos\DatosCondonacion;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\ReestructuradorCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\AutorizacionReestructura;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\RegistroReestructura;
use App\Dominios\Reestructuras\Modelos\RelacionCredito;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\EvaluadorReestructura;
use App\Dominios\Reestructuras\Servicios\MaquinaEstadosReestructura;
use App\Dominios\Reestructuras\Servicios\ServicioLiquidacionesRenovacion;
use App\Dominios\Reestructuras\Servicios\SimuladorReestructura;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aplica una solicitud AUTORIZADA en UNA transacción (orden de bloqueo: créditos por id ascendente →
 * solicitud; Créditos vuelve a bloquear su fila dentro de la misma transacción). Idempotente: una
 * solicitud aplicada devuelve su resultado sin repetir efectos (además del Idempotency-Key de la API).
 *
 *  - reestructura:   ReestructuradorCredito::aplicarNuevaVersionCondiciones (versión + calendario nuevos;
 *                    los anteriores se conservan) + relación reestructura + registro regulatorio. Si el
 *                    nuevo principal difiere de la simulación (hubo movimientos) → simulacion_desactualizada.
 *  - renovación / refinanciamiento / unificación: liga el crédito NUEVO (creado por Originación → Créditos,
 *                    pendiente de desembolso, misma persona, origen_credito = tipo) con relaciones origen →
 *                    destino y monto cotizado; entrega la liquidación a Desembolsos (outbox
 *                    reestructuras.liquidacion_pendiente con LiquidacionCreditosAnteriores).
 *  - condonación:    ServicioCredito::condonar (clase CONDONACION) autorizada por el primer autorizador.
 *  - castigo:        ReestructuradorCredito::castigar (cuentas de orden, crédito castigado, cobranza sigue).
 * Bloqueos de la persona se verifican otra vez aquí (control de proceso).
 */
final class AplicarReestructura
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ApoyoSolicitudes $apoyo,
        private readonly MaquinaEstadosReestructura $maquina,
        private readonly EvaluadorReestructura $evaluador,
        private readonly SimuladorReestructura $simulador,
        private readonly ReestructuradorCredito $reestructurador,
        private readonly ServicioCredito $creditos,
        private readonly ServicioLiquidacionesRenovacion $liquidaciones,
        private readonly InstalarReglasContablesReestructura $reglas,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array{credito_nuevo?: string|null, solicitud_credito?: string|null}  $d
     * @return array<string, mixed>
     */
    public function ejecutar(SolicitudReestructura $s, User $usuario, array $d = []): array
    {
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_APLICAR, $s->ambito());
        if ($s->estado === EstadoSolicitudReestructura::Aplicada) {
            return ['repetida' => true] + ($s->resultado ?? []);
        }
        $nuevo = $s->tipo->creaCreditoNuevo() ? $this->creditoNuevo($d) : null;
        $this->reglas->asegurar();

        return DB::transaction(function () use ($s, $usuario, $nuevo): array {
            $creditos = $this->apoyo->bloquear($s, $nuevo !== null ? [$nuevo->id] : []);
            if ($s->estado === EstadoSolicitudReestructura::Aplicada) {
                return ['repetida' => true] + ($s->resultado ?? []);
            }
            if ($s->estado !== EstadoSolicitudReestructura::Autorizada) {
                throw ErrorReestructura::transicionInvalida($s->estado->value, EstadoSolicitudReestructura::Aplicada->value);
            }
            $bloqueos = $this->evaluador->bloqueosVigentes($s);
            if ($bloqueos !== []) {
                throw new ErrorReestructura('persona_bloqueada', 'La persona tiene bloqueos vigentes: no se aplica la operación.', ['bloqueos' => $bloqueos], 409);
            }
            $autoriza = $this->primerAutorizador($s);

            $resultado = match ($s->tipo) {
                TipoReestructura::Reestructura => $this->reestructura($s, $creditos, $usuario, $autoriza),
                TipoReestructura::Renovacion, TipoReestructura::Refinanciamiento, TipoReestructura::Unificacion => $this->renovacion($s, $creditos, $nuevo ?? throw new ErrorReestructura('credito_nuevo_requerido', 'Indique el crédito nuevo.'), $usuario),
                TipoReestructura::Condonacion => $this->condonacion($s, $creditos, $usuario, $autoriza),
                TipoReestructura::Castigo => $this->castigo($s, $creditos, $usuario, $autoriza),
            };

            $this->maquina->cambiar($s, EstadoSolicitudReestructura::Aplicada, null, $usuario->id, [
                'resultado' => $resultado,
                'aplicado_por' => $usuario->id,
                'aplicado_en' => Carbon::now(),
                'credito_nuevo_id' => $nuevo?->id,
            ], ['resultado' => $resultado]);

            return ['repetida' => false] + $resultado;
        });
    }

    /**
     * @param  Collection<int, Credito>  $creditos
     * @return array<string, mixed>
     */
    private function reestructura(SolicitudReestructura $s, Collection $creditos, User $usuario, User $autoriza): array
    {
        /** @var Credito $c */
        $c = $creditos->first();
        $previo = $this->fotoPrevia($c);
        $r = $this->reestructurador->aplicarNuevaVersionCondiciones($this->simulador->datosNuevaVersion($s, $c, $usuario, $autoriza));
        $simulado = $s->simulacionVigente?->nuevo_principal;
        if ($simulado !== null && ! $simulado->isEqualTo((string) $r['nuevo_principal'])) {
            throw new ErrorReestructura('simulacion_desactualizada', 'El saldo del crédito cambió desde la simulación: vuelva a simular.', ['simulado' => (string) $simulado, 'actual' => $r['nuevo_principal']], 409);
        }
        RelacionCredito::query()->create([
            'credito_origen_id' => $c->id, 'credito_destino_id' => $c->id, 'tipo' => 'reestructura', 'solicitud_reestructura_id' => $s->id,
            'fecha' => $s->fecha_efectiva->toDateString(),
            'monto_cotizado' => $s->simulacionVigente !== null ? (string) $s->simulacionVigente->total_liquidacion : '0.00',
            'monto_trasladado' => $r['nuevo_principal'],
        ]);
        $this->registrar($s, $c, $previo, $r['version_condiciones_uuid'] ?? null);

        return ['tipo' => 'reestructura', 'credito' => $r];
    }

    /**
     * @param  Collection<int, Credito>  $creditos
     * @return array<string, mixed>
     */
    private function renovacion(SolicitudReestructura $s, Collection $creditos, Credito $nuevo, User $usuario): array
    {
        $nuevo->refresh();
        if ($nuevo->estado !== EstadoCredito::PendienteDesembolso) {
            throw new ErrorReestructura('credito_nuevo_invalido', 'El crédito nuevo debe estar pendiente de desembolso.', ['estado' => $nuevo->estado->value], 409);
        }
        if ($nuevo->persona_id !== $s->persona_id) {
            throw new ErrorReestructura('credito_nuevo_invalido', 'El crédito nuevo debe ser de la misma persona.', null, 422);
        }
        if ($nuevo->origen_credito !== $s->tipo->value) {
            throw new ErrorReestructura('credito_nuevo_invalido', "El crédito nuevo debe originarse con origen_credito = {$s->tipo->value}.", ['origen_credito' => $nuevo->origen_credito], 422);
        }
        if ($creditos->contains('id', $nuevo->id)) {
            throw new ErrorReestructura('credito_nuevo_invalido', 'El crédito nuevo no puede ser uno de los créditos a liquidar.', null, 422);
        }
        if (RelacionCredito::query()->where('credito_destino_id', $nuevo->id)->where('solicitud_reestructura_id', '<>', $s->id)->exists()) {
            throw new ErrorReestructura('credito_nuevo_ligado', 'El crédito nuevo ya está ligado a otra solicitud.', null, 409);
        }
        $total = Decimal::monto(0);
        $lista = [];
        $previo = ['estado' => 'vigente', 'dias' => 0];
        foreach ($creditos as $c) {
            if (! $c->estado->esActivo()) {
                throw new ErrorReestructura('credito_no_activo', "El crédito {$c->numero_contrato} ya no está activo.", null, 409);
            }
            $cot = $this->creditos->cotizarLiquidacion($c->uuid, $s->fecha_efectiva);
            $total = $total->plus((string) $cot['total']);
            $lista[] = [$c, (string) $cot['total']];
            $foto = $this->fotoPrevia($c);
            if ($foto['estado'] === 'vencido') {
                $previo['estado'] = 'vencido';
            }
            $previo['dias'] = max($previo['dias'], $foto['dias']);
        }
        if ($nuevo->desembolso_neto->isLessThan($total)) {
            throw new ErrorReestructura('monto_insuficiente', 'El desembolso neto del crédito nuevo no cubre la liquidación de los créditos anteriores.', ['desembolso_neto' => (string) $nuevo->desembolso_neto, 'liquidacion' => Decimal::texto($total)], 422);
        }
        foreach ($lista as [$c, $monto]) {
            RelacionCredito::query()->create([
                'credito_origen_id' => $c->id, 'credito_destino_id' => $nuevo->id, 'tipo' => $s->tipo->tipoRelacion(), 'solicitud_reestructura_id' => $s->id,
                'fecha' => $s->fecha_efectiva->toDateString(), 'monto_cotizado' => $monto,
            ]);
        }
        $this->registrar($s, $nuevo, ['estado' => $previo['estado'], 'dias' => $previo['dias'], 'saldo' => Decimal::texto($total)], null);

        $s->forceFill(['credito_nuevo_id' => $nuevo->id])->save();
        $liquidacion = $this->liquidaciones->cotizacionesParaRenovacion($s->uuid, $s->fecha_efectiva);
        $carga = $liquidacion->aArreglo() + ['credito_nuevo_uuid' => $nuevo->uuid];
        $this->outbox->registrar('reestructuras.liquidacion_pendiente', 'solicitud_reestructura', $s->id, $carga);

        return ['tipo' => $s->tipo->value, 'credito_nuevo_uuid' => $nuevo->uuid, 'numero_contrato_nuevo' => $nuevo->numero_contrato, 'liquidacion' => $carga];
    }

    /**
     * @param  Collection<int, Credito>  $creditos
     * @return array<string, mixed>
     */
    private function condonacion(SolicitudReestructura $s, Collection $creditos, User $usuario, User $autoriza): array
    {
        /** @var Credito $c */
        $c = $creditos->first();
        $solicitante = User::query()->findOrFail($s->solicitado_por);
        $r = $this->creditos->condonar(new DatosCondonacion(
            creditoUuid: $c->uuid,
            monto: (string) $s->monto_condonacion,
            fechaValor: $s->fecha_efectiva,
            origenUuid: $s->uuid,
            motivo: $s->motivo,
            solicitante: $solicitante,
            autorizadoPor: $autoriza,
            categorias: array_map(fn (string $v) => CategoriaConcepto::from($v), $s->categorias_condonacion ?? []),
            operacion: 'quita_reestructura',
        ));

        return ['tipo' => 'condonacion', 'movimiento_uuid' => $r->movimientoUuid, 'aplicado' => $r->aplicado, 'liquidado' => $r->liquidado, 'estado_credito' => $r->estadoCredito];
    }

    /**
     * @param  Collection<int, Credito>  $creditos
     * @return array<string, mixed>
     */
    private function castigo(SolicitudReestructura $s, Collection $creditos, User $usuario, User $autoriza): array
    {
        /** @var Credito $c */
        $c = $creditos->first();
        $dias = ApoyoSolicitudes::diasVencido($c, $s->fecha_efectiva);
        $minimo = PoliticaReestructura::vigente()->dias_minimos_castigo;
        if ($dias < $minimo) {
            throw new ErrorReestructura('castigo_prematuro', "El crédito tiene {$dias} días de atraso; el castigo requiere {$minimo}.", null, 409);
        }
        $r = $this->reestructurador->castigar(new DatosCastigo($c->uuid, $s->fecha_efectiva, $s->uuid, $s->motivo, $usuario, $autoriza, (string) $s->monto_no_reservado));

        return ['tipo' => 'castigo', 'credito' => $r];
    }

    /** @param  array{credito_nuevo?: string|null, solicitud_credito?: string|null}  $d */
    private function creditoNuevo(array $d): Credito
    {
        if (! empty($d['credito_nuevo'])) {
            /** @var Credito|null $c */
            $c = Credito::query()->where('uuid', $d['credito_nuevo'])->first();

            return $c ?? throw new ErrorReestructura('credito_no_encontrado', 'El crédito nuevo no existe.', null, 404);
        }
        if (! empty($d['solicitud_credito'])) {
            $s = SolicitudCredito::query()->where('uuid', $d['solicitud_credito'])->first();
            if ($s === null) {
                throw new ErrorReestructura('solicitud_credito_no_encontrada', 'La solicitud de crédito no existe.', null, 404);
            }

            // Idempotente por solicitud (Créditos): si el crédito ya existe lo devuelve.
            return $this->creditos->crearDesdeSolicitud($s->uuid);
        }
        throw new ErrorReestructura('credito_nuevo_requerido', 'Indique credito_nuevo o solicitud_credito (Originación con origen_credito = tipo).', ['credito_nuevo' => ['Obligatorio.']]);
    }

    private function primerAutorizador(SolicitudReestructura $s): User
    {
        $id = (int) AutorizacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->where('decision', 'autorizar')->orderBy('id')->value('usuario_id');
        /** @var User|null $u */
        $u = User::query()->whereKey($id)->first();

        return $u ?? throw new ErrorReestructura('sin_autorizacion', 'La solicitud no tiene autorizaciones registradas.', null, 409);
    }

    /** @return array{estado: string, dias: int, saldo: string} */
    private function fotoPrevia(Credito $c): array
    {
        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $c->id)->first();

        return ['estado' => $c->estado->value, 'dias' => (int) ($saldo->dias_atraso ?? 0), 'saldo' => (string) ($saldo->saldo_total ?? '0.00')];
    }

    /** @param  array{estado: string, dias: int, saldo: string}  $previo */
    private function registrar(SolicitudReestructura $s, Credito $c, array $previo, ?string $versionUuid): void
    {
        RegistroReestructura::query()->create([
            'credito_id' => $c->id,
            'solicitud_reestructura_id' => $s->id,
            'tipo' => $s->tipo->value,
            'numero' => RegistroReestructura::query()->where('credito_id', $c->id)->count() + 1,
            'fecha' => $s->fecha_efectiva->toDateString(),
            'estado_credito_previo' => $previo['estado'],
            'dias_atraso_previo' => $previo['dias'],
            'saldo_previo' => $previo['saldo'],
            'cartera_vencida_al_reestructurar' => $previo['estado'] === 'vencido',
            'pagos_sostenidos_requeridos' => PoliticaReestructura::vigente()->pagos_sostenidos_requeridos,
            'version_condiciones_uuid' => $versionUuid,
        ]);
    }
}
