<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Archiva la plantilla. Si estaba publicada, el tipo vuelve a resolverse con la plantilla
 * de la empresa (o queda sin plantilla); las versiones se conservan para restaurar.
 */
final class ArchivarPlantillaTicket
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function ejecutar(PlantillaTicket $plantilla, ?int $usuarioId): PlantillaTicket
    {
        return DB::transaction(function () use ($plantilla, $usuarioId): PlantillaTicket {
            /** @var PlantillaTicket $bloqueada */
            $bloqueada = PlantillaTicket::query()->whereKey($plantilla->id)->lockForUpdate()->firstOrFail();
            if (! $bloqueada->estado->puedePasarA(EstadoPlantilla::Archivada)) {
                throw new ErrorImpresion('transicion_invalida', 'La plantilla ya está archivada.');
            }
            $estadoAnterior = $bloqueada->estado;
            $bloqueada->estado = EstadoPlantilla::Archivada;
            $bloqueada->archivada_por = $usuarioId;
            $bloqueada->archivada_en = CarbonImmutable::now();
            $bloqueada->save();

            $this->auditoria->registrar('impresion.plantilla.archivada', $bloqueada, ['estado' => $estadoAnterior->value], ['estado' => 'archivada']);
            if ($estadoAnterior === EstadoPlantilla::Publicada) {
                $this->outbox->registrar('impresion.plantilla_archivada', 'plantilla_ticket', $bloqueada->id, [
                    'plantilla' => $bloqueada->uuid,
                    'tipo_comprobante' => $bloqueada->tipo_comprobante->value,
                    'sucursal_id' => $bloqueada->sucursal_id,
                ]);
            }

            return $bloqueada;
        });
    }
}
