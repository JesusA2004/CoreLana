<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Originacion\Servicios\AgendaComite;
use App\Dominios\Originacion\Servicios\ControlAprobacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\SimuladorOriginacion;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use DateTimeImmutable;

/**
 * dictaminada | en_comite → contrapropuesta. Nuevas condiciones (monto/plazo/frecuencia/gracia/
 * fechas) RE-SIMULADAS con la versión de producto de la solicitud (Motor); deben cumplir los
 * rangos de esa versión. Quien contrapropone ejerce facultad de aprobación por el nuevo monto
 * (permiso originacion.solicitud.contraproponer, segregación y límite).
 */
final class Contraproponer
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ControlAprobacion $control,
        private readonly VerificadorSolicitud $verificador,
        private readonly SimuladorOriginacion $simulador,
        private readonly AgendaComite $agenda,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Validados: monto, plazo, frecuencia, periodos_gracia?, fecha_desembolso_estimada?, fecha_primer_pago_estimada?, motivo
     */
    public function ejecutar(SolicitudCredito $s, array $datos, User $usuario): Contrapropuesta
    {
        $contrapropuesta = null;
        $this->maquina->ejecutar($s, EstadoSolicitud::Contrapropuesta, $usuario, (string) $datos['motivo'], function (SolicitudCredito $fila) use ($datos, $usuario, &$contrapropuesta) {
            $monto = Decimal::desdeEntrada($datos['monto']);
            $this->control->exigirFacultad($usuario, $fila, Permisos::SOLICITUD_CONTRAPROPONER, $monto);

            $desembolso = new DateTimeImmutable((string) ($datos['fecha_desembolso_estimada'] ?? $fila->fecha_desembolso_estimada->format('Y-m-d')));
            $primerPago = empty($datos['fecha_primer_pago_estimada']) ? null : new DateTimeImmutable((string) $datos['fecha_primer_pago_estimada']);
            $sim = $this->verificador->datosSimulacion($fila, $monto, (int) $datos['plazo'], Frecuencia::from((string) $datos['frecuencia']), $desembolso, $primerPago, (int) ($datos['periodos_gracia'] ?? 0));

            $version = $this->control->version($fila);
            $errores = array_filter($this->simulador->errores($version, $sim), fn ($k) => ! str_starts_with((string) $k, 'cliente.'), ARRAY_FILTER_USE_KEY);
            if ($errores !== []) {
                throw ErrorOriginacion::validacion($errores, 'La contrapropuesta no cumple los rangos de la versión del producto de la solicitud.', 'rangos_producto');
            }
            $r = $this->simulador->simular($version, $sim);

            $contrapropuesta = Contrapropuesta::create([
                'solicitud_credito_id' => $fila->id,
                'propuesta_por' => $usuario->id,
                'monto' => $monto,
                'plazo' => $sim->plazo,
                'frecuencia' => $sim->frecuencia,
                'periodos_gracia' => $sim->periodosGracia,
                'fecha_desembolso_estimada' => $desembolso->format('Y-m-d'),
                'fecha_primer_pago_estimada' => $primerPago?->format('Y-m-d'),
                'tasa_anual' => $r->regla->tasaAnual,
                'regla_tasa_id' => (string) $r->regla->id,
                'cuota_periodica' => $r->cuotaMaxima(),
                'total_pagos' => $r->tabla->totales->totalPagos,
                'cat_porcentaje' => $r->cat?->catPorcentaje,
                'motivo' => $datos['motivo'],
                'estado' => 'pendiente',
            ]);

            $punto = $this->agenda->resolverPendiente($fila, 'contrapropuesta');

            return array_filter(['contrapropuesta_uuid' => $contrapropuesta->uuid, 'punto_agenda_uuid' => $punto?->uuid]);
        });

        /** @var Contrapropuesta $contrapropuesta */
        return $contrapropuesta;
    }
}
