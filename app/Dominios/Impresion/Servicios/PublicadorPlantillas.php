<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Publica un diseño como nueva versión inmutable (usado por publicar y restaurar).
 *
 * - Bloquea en una sola consulta, ordenada por id, la plantilla y las publicadas del mismo
 *   (tipo, sucursal) para evitar interbloqueos; el índice único parcial es la última garantía.
 * - Si otra plantilla estaba publicada para el mismo (tipo, sucursal) se archiva; en ese caso
 *   la vigencia debe ser inmediata (no se deja un hueco sin plantilla).
 * - Una nueva versión de la MISMA plantilla puede programarse a futuro: hasta su vigencia se
 *   sigue imprimiendo la versión anterior.
 */
final class PublicadorPlantillas
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $diseno  ya validado
     */
    public function publicar(PlantillaTicket $plantilla, array $diseno, ?CarbonImmutable $vigenteDesde, ?int $restauradaDe, ?int $usuarioId): VersionPlantillaTicket
    {
        return DB::transaction(function () use ($plantilla, $diseno, $vigenteDesde, $restauradaDe, $usuarioId): VersionPlantillaTicket {
            $ahora = CarbonImmutable::now();
            $vigente = $vigenteDesde === null || $vigenteDesde->lessThan($ahora) ? $ahora : $vigenteDesde;

            $filas = PlantillaTicket::query()
                ->where(function ($q) use ($plantilla): void {
                    $q->whereKey($plantilla->id)->orWhere(function ($q) use ($plantilla): void {
                        $q->where('tipo_comprobante', $plantilla->tipo_comprobante->value)
                            ->where('estado', EstadoPlantilla::Publicada->value)
                            ->whereRaw('COALESCE(sucursal_id, 0) = ?', [$plantilla->sucursal_id ?? 0]);
                    });
                })
                ->orderBy('id')->lockForUpdate()->get();

            /** @var PlantillaTicket $bloqueada */
            $bloqueada = $filas->firstOrFail(fn (PlantillaTicket $p) => $p->id === $plantilla->id);
            if ($restauradaDe === null && $bloqueada->estado === EstadoPlantilla::Archivada) {
                throw new ErrorImpresion('plantilla_archivada', 'Para volver a usar una plantilla archivada restaure una de sus versiones.');
            }
            if (! $bloqueada->estado->puedePasarA(EstadoPlantilla::Publicada)) {
                throw new ErrorImpresion('transicion_invalida', 'La plantilla no puede publicarse en su estado actual.');
            }

            $reemplazadas = $filas->filter(fn (PlantillaTicket $p) => $p->id !== $bloqueada->id);
            if ($reemplazadas->isNotEmpty() && $vigente->greaterThan($ahora)) {
                throw new ErrorImpresion('vigencia_no_inmediata', 'Al reemplazar la plantilla publicada de otro registro la vigencia debe ser inmediata.');
            }
            foreach ($reemplazadas as $otra) {
                $otra->estado = EstadoPlantilla::Archivada;
                $otra->archivada_por = $usuarioId;
                $otra->archivada_en = $ahora;
                $otra->save();
                $this->auditoria->registrar('impresion.plantilla.archivada', $otra, ['estado' => 'publicada'], ['estado' => 'archivada'], ['reemplazada_por' => $bloqueada->uuid]);
            }

            $numero = $bloqueada->version + 1;
            $hash = ValidadorDiseno::hash($diseno);
            $version = VersionPlantillaTicket::create([
                'plantilla_id' => $bloqueada->id,
                'version' => $numero,
                'ancho_papel' => $bloqueada->ancho_papel,
                'diseno' => $diseno,
                'hash_diseno' => $hash,
                'recursos' => ValidadorDiseno::recursosReferenciados($diseno),
                'vigente_desde' => $vigente,
                'restaurada_de' => $restauradaDe,
                'publicada_por' => $usuarioId,
                'publicada_en' => $ahora,
            ]);

            $antes = ['estado' => $bloqueada->estado->value, 'version' => $bloqueada->version];
            $bloqueada->estado = EstadoPlantilla::Publicada;
            $bloqueada->version = $numero;
            $bloqueada->vigente_desde = $vigente;
            $bloqueada->publicada_por = $usuarioId;
            $bloqueada->publicada_en = $ahora;
            $bloqueada->archivada_por = null;
            $bloqueada->archivada_en = null;
            if ($restauradaDe !== null) {
                // El borrador de trabajo pasa a ser el diseño restaurado.
                $bloqueada->diseno = $diseno;
                $bloqueada->hash_diseno = $hash;
            }
            $bloqueada->save();

            $this->auditoria->registrar(
                $restauradaDe === null ? 'impresion.plantilla.publicada' : 'impresion.plantilla.restaurada',
                $bloqueada,
                $antes,
                ['estado' => 'publicada', 'version' => $numero, 'hash_diseno' => $hash, 'vigente_desde' => $vigente->toIso8601String()],
                $restauradaDe === null ? null : ['restaurada_de' => $restauradaDe],
            );
            $this->outbox->registrar('impresion.plantilla_publicada', 'plantilla_ticket', $bloqueada->id, [
                'plantilla' => $bloqueada->uuid,
                'version' => $numero,
                'tipo_comprobante' => $bloqueada->tipo_comprobante->value,
                'sucursal_id' => $bloqueada->sucursal_id,
                'vigente_desde' => $vigente->toIso8601String(),
            ]);

            return $version;
        });
    }
}
