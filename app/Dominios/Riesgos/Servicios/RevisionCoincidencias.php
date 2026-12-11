<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Riesgos\Enums\EstadoCoincidencia;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\CoincidenciaLista;
use App\Dominios\Riesgos\Modelos\ListaControl;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Revisión humana de coincidencias: pendiente → descartada | confirmada. Confirmar crea un bloqueo
 * PLD en Personas con su acción pública GestionarBloqueos (origen automatico, referencia
 * coincidencia_lista + uuid, autorizado por quien revisa), en la misma transacción.
 */
final class RevisionCoincidencias
{
    public function __construct(
        private readonly GestionarBloqueos $bloqueos,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function revisar(CoincidenciaLista $coincidencia, EstadoCoincidencia $decision, string $comentario, int $usuarioId): CoincidenciaLista
    {
        if ($decision === EstadoCoincidencia::Pendiente) {
            throw new ErrorRiesgos('decision_invalida', 'La decisión debe ser descartada o confirmada.');
        }

        return DB::transaction(function () use ($coincidencia, $decision, $comentario, $usuarioId) {
            /** @var CoincidenciaLista $fila */
            $fila = CoincidenciaLista::query()->whereKey($coincidencia->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoCoincidencia::Pendiente) {
                throw ErrorRiesgos::conflicto('coincidencia_revisada', 'La coincidencia ya fue revisada.');
            }

            $bloqueoId = null;
            if ($decision === EstadoCoincidencia::Confirmada) {
                /** @var Persona $persona */
                $persona = Persona::query()->whereKey($fila->persona_id)->firstOrFail();
                /** @var ListaControl $lista */
                $lista = ListaControl::query()->whereKey($fila->lista_control_id)->firstOrFail();
                $bloqueo = $this->bloqueos->bloquear(
                    $persona,
                    TipoBloqueo::Pld,
                    mb_substr('Coincidencia confirmada con lista de control "'.$lista->nombre.'" ('.$lista->tipo->value.'). '.$comentario, 0, 500),
                    origen: 'automatico',
                    referenciaTipo: 'coincidencia_lista',
                    referenciaUuid: $fila->uuid,
                    autorizadoPor: $usuarioId,
                );
                $bloqueoId = $bloqueo->id;
            }

            $fila->forceFill([
                'estado' => $decision, 'revisada_por' => $usuarioId, 'revisada_en' => CarbonImmutable::now(),
                'comentario_revision' => $comentario, 'bloqueo_persona_id' => $bloqueoId,
            ])->save();

            $this->auditoria->registrar('riesgos.coincidencia.'.($decision === EstadoCoincidencia::Confirmada ? 'confirmada' : 'descartada'), $fila,
                ['estado' => 'pendiente'], ['estado' => $decision->value, 'bloqueo_persona_id' => $bloqueoId]);
            $this->outbox->registrar('riesgos.coincidencia_'.($decision === EstadoCoincidencia::Confirmada ? 'confirmada' : 'descartada'), 'coincidencia_lista', $fila->id, [
                'coincidencia_uuid' => $fila->uuid, 'estado' => $decision->value,
            ]);

            return $fila;
        });
    }
}
