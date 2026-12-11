<?php

namespace App\Nucleo\Documentos;

use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;

/**
 * Generación de PDF en cola 'documentos' (lotes: estados de cuenta, recibos, calendarios).
 *
 *   GenerarDocumentoPdf::dispatch($empresaId, 'estado_cuenta', 'pdf.creditos.estado_cuenta', $datos,
 *       OpcionesPdf::carta()->aArreglo(), $ruta, $credito->getMorphClass(), $credito->id, $usuarioId);
 *
 * $datos debe ser serializable (escalares/arrays, montos como cadena). Idempotente por ruta:
 * si ya existe un documento registrado en esa ruta no se regenera.
 */
final class GenerarDocumentoPdf implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public int $timeout = 180;

    /**
     * @param  array<string, mixed>  $datos
     * @param  array<string, mixed>  $opciones  OpcionesPdf::aArreglo()
     */
    public function __construct(
        public int $empresaId,
        public string $tipo,
        public string $vista,
        public array $datos,
        public array $opciones,
        public string $ruta,
        public ?string $referenciaTipo = null,
        public ?int $referenciaId = null,
        public ?int $usuarioId = null,
        public ?string $disco = null,
    ) {
        $this->onQueue((string) config('documentos.cola', 'documentos'));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(AlmacenDocumentos $almacen): void
    {
        $disco = $this->disco ?? (string) config('documentos.disco', 'local');
        if (DocumentoGenerado::query()->where('disco', $disco)->where('ruta', $this->ruta)->exists()) {
            return;
        }

        // La referencia se registra sin cargar el modelo (puede pertenecer a otro dominio).
        $almacen->generarConReferencia($this->tipo, $this->vista, $this->datos, OpcionesPdf::desdeArreglo($this->opciones), $this->ruta, $this->referenciaTipo, $this->referenciaId, $this->usuarioId, $disco);

        if (! Storage::disk($disco)->exists($this->ruta)) {
            throw new ErrorGeneracionPdf('El PDF generado no quedó en el almacenamiento.');
        }
    }
}
