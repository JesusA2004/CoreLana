<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Escuchas;

use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * Base de los consumidores de eventos outbox del dominio: filtra por tipo, exige empresa
 * y procesa cada evento UNA vez (eventos_procesados + efectos en la misma transacción).
 */
trait ConsumidorOutbox
{
    /**
     * @return list<string>
     */
    abstract protected function tipos(): array;

    abstract protected function procesar(EventoOutbox $evento): void;

    public function handle(EventoOutbox $evento): void
    {
        if (! in_array($evento->tipo, $this->tipos(), true) || $evento->empresaId === null) {
            return;
        }

        ProcesadorIdempotente::unaVez('comunicaciones.'.class_basename(static::class), $evento->uuid, fn () => $this->procesar($evento));
    }

    /**
     * Primer valor de cadena no vacío entre varias claves posibles (contratos aún no finales).
     *
     * @param  array<string, mixed>  $carga
     * @param  list<string>  $claves
     */
    protected static function cadena(array $carga, array $claves): ?string
    {
        foreach ($claves as $clave) {
            $valor = $carga[$clave] ?? null;
            if ((is_string($valor) && $valor !== '') || is_int($valor)) {
                return (string) $valor;
            }
        }

        return null;
    }
}
