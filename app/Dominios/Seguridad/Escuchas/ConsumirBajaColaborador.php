<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Escuchas;

use App\Dominios\Seguridad\Acciones\DarDeBajaUsuario;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * personas.colaborador_dado_de_baja (manual en Personas o por el conector People) → baja del usuario
 * ligado al colaborador en la empresa del evento (DarDeBajaUsuario). Consumidor idempotente.
 * Carga esperada: usuario_id (puede ser null: colaborador sin acceso), fecha_baja, origen.
 */
final class ConsumirBajaColaborador
{
    public const CONSUMIDOR = 'seguridad.baja_colaborador';

    public function __construct(private readonly DarDeBajaUsuario $baja) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'personas.colaborador_dado_de_baja' || $evento->empresaId === null) {
            return;
        }

        $usuarioId = $evento->carga['usuario_id'] ?? null;

        if (! is_int($usuarioId) && ! (is_string($usuarioId) && ctype_digit($usuarioId))) {
            return;
        }

        $origen = is_string($evento->carga['origen'] ?? null) ? 'personas:'.$evento->carga['origen'] : 'personas';
        $fecha = is_string($evento->carga['fecha_baja'] ?? null) ? $evento->carga['fecha_baja'] : '';

        ProcesadorIdempotente::unaVez(self::CONSUMIDOR, $evento->uuid, function () use ($usuarioId, $origen, $fecha, $evento): void {
            $usuario = User::query()->find((int) $usuarioId);

            if ($usuario !== null) {
                $this->baja->ejecutar($usuario, trim('Baja de colaborador '.$fecha), null, mb_substr($origen, 0, 40), $evento->uuid);
            }
        });
    }
}
