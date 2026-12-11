<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoContrato;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\ControlAprobacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Dominios\Personas\Modelos\Cliente;
use App\Models\User;
use App\Nucleo\Outbox\Outbox;

/**
 * contrato_firmado → lista_para_desembolso (estado final de Originación).
 * Re-verifica bloqueos/conflictos (momento lista_desembolso) y emite el evento de contrato
 * con Créditos/Desembolsos: originacion.solicitud_lista_para_desembolso (además del genérico
 * originacion.lista_para_desembolso de la máquina de estados).
 */
final class MarcarListaParaDesembolso
{
    public const EVENTO = 'originacion.solicitud_lista_para_desembolso';

    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ControlAprobacion $control,
        private readonly VerificadorSolicitud $verificador,
        private readonly Outbox $outbox,
    ) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, ?string $motivo = null): SolicitudCredito
    {
        return $this->maquina->ejecutar($s, EstadoSolicitud::ListaParaDesembolso, $usuario, $motivo ?? 'Lista para desembolso', function (SolicitudCredito $fila) use ($usuario) {
            $verificaciones = array_values(array_filter(
                $this->control->verificaciones($fila, $usuario, MomentoVerificacion::ListaDesembolso),
                fn ($v) => $v->rechaza() || in_array($v->tipo->value, ['bloqueos', 'conflicto_interes'], true),
            ));
            VerificadorSolicitud::exigirSinRechazos($verificaciones);
            $this->verificador->registrar($verificaciones, $fila->id, $fila->cliente_id, MomentoVerificacion::ListaDesembolso, $usuario->id);

            /** @var CondicionesAprobadas $condiciones */
            $condiciones = CondicionesAprobadas::query()->where('solicitud_credito_id', $fila->id)->firstOrFail();
            /** @var Contrato|null $contrato */
            $contrato = Contrato::query()->where('solicitud_credito_id', $fila->id)->where('estado', EstadoContrato::Firmado->value)->first();
            if ($contrato === null) {
                throw ErrorOriginacion::conflicto('La solicitud no tiene contrato firmado.', 'sin_contrato_firmado');
            }

            $this->outbox->registrar(self::EVENTO, 'solicitud_credito', $fila->id, [
                'solicitud_uuid' => $fila->uuid,
                'folio' => $fila->folio,
                'condiciones_aprobadas_uuid' => $condiciones->uuid,
                'contrato_uuid' => $contrato->uuid,
                'numero_contrato' => $contrato->numero_contrato,
                'cliente_uuid' => Cliente::query()->whereKey($fila->cliente_id)->value('uuid'),
                'sucursal_id' => $fila->sucursal_id,
                'monto' => (string) $condiciones->monto,
                'fecha_desembolso_estimada' => $condiciones->fecha_desembolso_estimada->format('Y-m-d'),
            ]);

            return ['condiciones_aprobadas_uuid' => $condiciones->uuid, 'contrato_uuid' => $contrato->uuid];
        });
    }
}
