<?php

namespace App\Dominios\Personas\Servicios;

use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Models\User;

/**
 * CONTRATO PÚBLICO de conflictos de interés (persona que es colaborador y cliente).
 *
 * Uso típico (Cobranza, Originación, Pagos):
 *   if (app(ConflictosDeInteres::class)->usuarioEsTitular($gestor, $cliente->persona_id)) { denegar }
 *
 * Un gestor/analista/cajero no puede cobrar, aprobar ni operar créditos propios.
 */
final class ConflictosDeInteres
{
    /**
     * @return list<array{tipo: string, colaborador_uuid: string, usuario_id: int|null}>
     */
    public function conflictosDeInteres(int $personaId): array
    {
        return array_values(Colaborador::query()
            ->where('persona_id', $personaId)
            ->where('estado', '<>', EstadoColaborador::Baja->value)
            ->whereHas('persona.cliente')
            ->get()
            ->map(fn (Colaborador $c) => ['tipo' => 'colaborador_es_cliente', 'colaborador_uuid' => $c->uuid, 'usuario_id' => $c->usuario_id])
            ->all());
    }

    /**
     * ¿El usuario que opera es la misma persona titular? (vía users.persona_id o
     * colaboradores.usuario_id).
     */
    public function usuarioEsTitular(User $usuario, int $personaId): bool
    {
        if ((int) $usuario->getAttribute('persona_id') === $personaId) {
            return true;
        }

        return Colaborador::query()->where('usuario_id', $usuario->id)->where('persona_id', $personaId)->exists();
    }
}
