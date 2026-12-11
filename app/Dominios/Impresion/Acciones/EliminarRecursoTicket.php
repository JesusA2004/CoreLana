<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\RecursoTicket;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Baja lógica: el recurso deja de poder usarse en borradores nuevos. Los archivos se
 * conservan porque las versiones publicadas (inmutables) y los paquetes offline los citan.
 */
final class EliminarRecursoTicket
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(RecursoTicket $recurso, ?int $usuarioId): RecursoTicket
    {
        return DB::transaction(function () use ($recurso, $usuarioId): RecursoTicket {
            /** @var RecursoTicket $bloqueado */
            $bloqueado = RecursoTicket::query()->whereKey($recurso->id)->lockForUpdate()->firstOrFail();
            if ($bloqueado->eliminado_en !== null) {
                throw new ErrorImpresion('recurso_eliminado', 'El recurso ya fue dado de baja.');
            }
            $bloqueado->eliminado_en = CarbonImmutable::now();
            $bloqueado->eliminado_por = $usuarioId;
            $bloqueado->save();

            $this->auditoria->registrar('impresion.recurso.eliminado', $bloqueado);

            return $bloqueado;
        });
    }
}
