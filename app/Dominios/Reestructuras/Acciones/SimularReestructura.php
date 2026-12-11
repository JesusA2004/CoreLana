<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\SimulacionReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\CondicionesSolicitud;
use App\Dominios\Reestructuras\Servicios\EvaluadorReestructura;
use App\Dominios\Reestructuras\Servicios\MaquinaEstadosReestructura;
use App\Dominios\Reestructuras\Servicios\SimuladorReestructura;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Simula (o re-simula con condiciones ajustadas) una solicitud en borrador/simulada: fotografía
 * inmutable en simulaciones_reestructura, evaluación (bloqueos, políticas, capacidad, riesgo) y número
 * de autorizaciones requeridas. Transición → simulada.
 */
final class SimularReestructura
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ApoyoSolicitudes $apoyo,
        private readonly SimuladorReestructura $simulador,
        private readonly EvaluadorReestructura $evaluador,
        private readonly MaquinaEstadosReestructura $maquina,
    ) {}

    /**
     * @param  array<string, mixed>  $d  condiciones a ajustar + ingreso_mensual / egreso_mensual (cadenas)
     */
    public function ejecutar(SolicitudReestructura $s, array $d, User $usuario): SimulacionReestructura
    {
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_SIMULAR, $s->ambito());
        if (! in_array($s->estado, [EstadoSolicitudReestructura::Borrador, EstadoSolicitudReestructura::Simulada], true)) {
            throw ErrorReestructura::transicionInvalida($s->estado->value, EstadoSolicitudReestructura::Simulada->value);
        }
        $cambios = CondicionesSolicitud::normalizar(array_intersect_key($d, array_flip(CondicionesSolicitud::CAMPOS)), $s->tipo, false);
        $capacidad = [];
        foreach (['ingreso_mensual', 'egreso_mensual'] as $k) {
            if (isset($d[$k])) {
                try {
                    $capacidad[$k] = (string) Decimal::monto(Decimal::desdeEntrada($d[$k]));
                } catch (\InvalidArgumentException $e) {
                    throw new ErrorReestructura('monto_invalido', "{$k}: envíe una cadena decimal.", [$k => [$e->getMessage()]]);
                }
            }
        }

        return DB::transaction(function () use ($s, $cambios, $capacidad, $usuario): SimulacionReestructura {
            $creditos = $this->apoyo->bloquear($s);
            if ($cambios !== []) {
                $s->forceFill($cambios)->save();
            }
            $calc = $this->simulador->calcular($s, $creditos);
            $evaluacion = $this->evaluador->evaluar($s, $creditos, $calc, $capacidad, $usuario->id);

            /** @var SimulacionReestructura $sim */
            $sim = SimulacionReestructura::query()->create([
                'solicitud_reestructura_id' => $s->id,
                'numero' => (int) SimulacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->max('numero') + 1,
                'fecha' => $calc['fecha'],
                'saldo_actual' => $calc['saldo_actual'],
                'condiciones_anteriores' => $calc['condiciones_anteriores'],
                'condiciones_nuevas' => $calc['condiciones_nuevas'],
                'tabla_nueva' => $calc['tabla_nueva'],
                'total_liquidacion' => $calc['total_liquidacion'],
                'monto_capitalizado' => $calc['monto_capitalizado'],
                'nuevo_principal' => $calc['nuevo_principal'],
                'costo_restante_anterior' => $calc['costo_restante_anterior'],
                'costo_total_nuevo' => $calc['costo_total_nuevo'],
                'diferencia' => $calc['diferencia'],
                'cat_anterior' => $calc['cat_anterior'],
                'cat_nuevo' => $calc['cat_nuevo'],
                'generado_por' => $usuario->id,
            ]);
            /** @var BigDecimal $monto */
            $monto = $s->tipo->value === 'condonacion' ? ($s->monto_condonacion ?? Decimal::monto(0)) : $calc['total_liquidacion']->plus($s->dinero_nuevo);
            $requeridas = $this->apoyo->autorizacionesRequeridas($s, $monto, $creditos->firstWhere('id', $s->credito_principal_id));
            $this->maquina->cambiar($s, EstadoSolicitudReestructura::Simulada, 'Simulación '.$sim->numero, $usuario->id, [
                'simulacion_vigente_id' => $sim->id,
                'evaluacion' => $evaluacion,
                'autorizaciones_requeridas' => $requeridas,
            ], ['simulacion_uuid' => $sim->uuid, 'evaluacion' => $evaluacion['resultado']]);

            return $sim;
        });
    }
}
