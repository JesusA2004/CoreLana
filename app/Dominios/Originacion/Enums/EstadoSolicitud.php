<?php

namespace App\Dominios\Originacion\Enums;

/**
 * Máquina de estados de la solicitud de crédito (tabla de transiciones explícita).
 *
 *   captura → en_mesa_control → en_investigacion → en_analisis → dictaminada
 *   en_mesa_control | en_investigacion | en_analisis | dictaminada → devuelta_a_promotor (con observaciones)
 *   devuelta_a_promotor → en_mesa_control (reenvío tras corregir)
 *   dictaminada → en_comite | aprobada | rechazada | contrapropuesta
 *   en_comite → aprobada | rechazada | contrapropuesta
 *   contrapropuesta → aceptada_por_cliente → aprobada
 *   contrapropuesta → rechazada_por_cliente
 *   aprobada → contrato_generado → contrato_firmado → lista_para_desembolso
 *   + rechazada (con motivo de catálogo) desde mesa de control/investigación/análisis
 *   + cancelada / expirada desde cualquier estado no final.
 */
enum EstadoSolicitud: string
{
    case Captura = 'captura';
    case EnMesaControl = 'en_mesa_control';
    case EnInvestigacion = 'en_investigacion';
    case EnAnalisis = 'en_analisis';
    case Dictaminada = 'dictaminada';
    case EnComite = 'en_comite';
    case Aprobada = 'aprobada';
    case Rechazada = 'rechazada';
    case Contrapropuesta = 'contrapropuesta';
    case AceptadaPorCliente = 'aceptada_por_cliente';
    case RechazadaPorCliente = 'rechazada_por_cliente';
    case ContratoGenerado = 'contrato_generado';
    case ContratoFirmado = 'contrato_firmado';
    case ListaParaDesembolso = 'lista_para_desembolso';
    case Cancelada = 'cancelada';
    case Expirada = 'expirada';
    case DevueltaAPromotor = 'devuelta_a_promotor';

    /**
     * Destinos permitidos desde cada estado (sin cancelada/expirada, que se agregan a todo no final).
     *
     * @return list<self>
     */
    public function siguientes(): array
    {
        $propios = match ($this) {
            self::Captura => [self::EnMesaControl],
            self::EnMesaControl => [self::EnInvestigacion, self::Rechazada, self::DevueltaAPromotor],
            self::EnInvestigacion => [self::EnAnalisis, self::Rechazada, self::DevueltaAPromotor],
            self::EnAnalisis => [self::Dictaminada, self::Rechazada, self::DevueltaAPromotor],
            self::Dictaminada => [self::EnComite, self::Aprobada, self::Rechazada, self::Contrapropuesta, self::DevueltaAPromotor],
            self::DevueltaAPromotor => [self::EnMesaControl],
            self::EnComite => [self::Aprobada, self::Rechazada, self::Contrapropuesta],
            self::Contrapropuesta => [self::AceptadaPorCliente, self::RechazadaPorCliente],
            self::AceptadaPorCliente => [self::Aprobada],
            self::Aprobada => [self::ContratoGenerado],
            self::ContratoGenerado => [self::ContratoFirmado],
            self::ContratoFirmado => [self::ListaParaDesembolso],
            default => [],
        };

        return $this->esFinal() ? [] : [...$propios, self::Cancelada, self::Expirada];
    }

    public function puedeTransitarA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    public function esFinal(): bool
    {
        return in_array($this, [self::Rechazada, self::RechazadaPorCliente, self::Cancelada, self::Expirada, self::ListaParaDesembolso], true);
    }

    /**
     * Evento outbox emitido al entrar a este estado: originacion.<estado>.
     */
    public function evento(): string
    {
        return 'originacion.'.$this->value;
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $e) => $e->value, self::cases());
    }

    /**
     * Tabla completa (documentación y pruebas).
     *
     * @return array<string, list<string>>
     */
    public static function tablaTransiciones(): array
    {
        $tabla = [];
        foreach (self::cases() as $e) {
            $tabla[$e->value] = array_map(fn (self $d) => $d->value, $e->siguientes());
        }

        return $tabla;
    }
}
