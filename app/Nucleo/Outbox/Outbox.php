<?php

namespace App\Nucleo\Outbox;

use App\Nucleo\Observabilidad\Correlacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Transactional Outbox: los eventos derivados de una operación financiera se guardan
 * en la MISMA transacción que la operación. Un proceso relevo (corelana:outbox:publicar)
 * los entrega después a la cola. Entrega "al menos una vez": los consumidores deben ser
 * idempotentes (ver ProcesadorIdempotente).
 */
final class Outbox
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * @param  array<string, mixed>  $carga  Solo escalares/arrays; montos como cadenas decimales.
     */
    public function registrar(string $tipo, string $agregadoTipo, int $agregadoId, array $carga): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Los eventos outbox deben registrarse dentro de la transacción de negocio.');
        }

        $uuid = (string) Str::uuid7();

        DB::insert(
            'INSERT INTO eventos_outbox (uuid, empresa_id, tipo, agregado_tipo, agregado_id, carga, id_correlacion, ocurrido_en)
             VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, now())',
            [$uuid, $this->contexto->id(), $tipo, $agregadoTipo, $agregadoId, json_encode($carga, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), Correlacion::id()]
        );

        return $uuid;
    }
}
