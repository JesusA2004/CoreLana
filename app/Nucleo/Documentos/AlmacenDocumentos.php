<?php

namespace App\Nucleo\Documentos;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Renderiza un PDF, lo guarda en el disco configurado bajo empresas/{uuid}/... y registra
 * su SHA-256 en documentos_generados. Punto único para TODOS los dominios (contratos,
 * estados de cuenta, recibos, calendarios, convenios).
 *
 *   $doc = app(AlmacenDocumentos::class)->generar('recibo', 'pdf.pagos.recibo', $datos,
 *       OpcionesPdf::carta(), AlmacenDocumentos::ruta('recibos', $pago->uuid.'.pdf'), $pago, $usuarioId);
 *
 * Si la transacción que lo envuelve revierte, el archivo se borra (sin huérfanos).
 */
final class AlmacenDocumentos
{
    public function __construct(
        private readonly GeneradorPdf $generador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * Ruta canónica empresas/{empresa_uuid}/{segmentos...} de la empresa en contexto.
     */
    public static function ruta(string ...$segmentos): string
    {
        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        $uuid = (string) Empresa::query()->whereKey($empresaId)->value('uuid');

        foreach ($segmentos as $s) {
            if ($s === '' || str_contains($s, '..') || str_contains($s, '\\')) {
                throw new InvalidArgumentException('Segmento de ruta inválido.');
            }
        }

        return 'empresas/'.$uuid.'/'.implode('/', array_map(fn (string $s) => trim($s, '/'), $segmentos));
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function generar(string $tipo, string $vista, array $datos, OpcionesPdf $opciones, string $ruta, ?Model $referencia = null, ?int $usuarioId = null, ?string $disco = null): DocumentoGenerado
    {
        $id = $referencia?->getKey();

        return $this->generarConReferencia($tipo, $vista, $datos, $opciones, $ruta, $referencia?->getMorphClass(), $id === null ? null : (int) $id, $usuarioId, $disco);
    }

    /**
     * Variante sin modelo cargado (jobs): referencia por morph + id.
     *
     * @param  array<string, mixed>  $datos
     */
    public function generarConReferencia(string $tipo, string $vista, array $datos, OpcionesPdf $opciones, string $ruta, ?string $referenciaTipo = null, ?int $referenciaId = null, ?int $usuarioId = null, ?string $disco = null): DocumentoGenerado
    {
        $empresaId = $this->contexto->idRequerido();
        $prefijo = 'empresas/'.Empresa::query()->whereKey($empresaId)->value('uuid').'/';
        if (! str_starts_with($ruta, $prefijo)) {
            throw new InvalidArgumentException('La ruta del documento debe estar bajo la carpeta de la empresa en contexto.');
        }

        $disco ??= (string) config('documentos.disco', 'local');
        $bytes = $this->generador->renderizar($vista, $datos, $opciones);
        if (! str_starts_with($bytes, '%PDF')) {
            throw new ErrorGeneracionPdf('El generador no devolvió un PDF válido.');
        }

        if (! Storage::disk($disco)->put($ruta, $bytes)) {
            throw new ErrorGeneracionPdf('No fue posible guardar el PDF en el almacenamiento.');
        }

        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(fn () => Storage::disk($disco)->delete($ruta));
        }

        try {
            return DocumentoGenerado::create([
                'tipo' => $tipo,
                'vista' => $vista,
                'disco' => $disco,
                'ruta' => $ruta,
                'hash_sha256' => hash('sha256', $bytes),
                'tamano_bytes' => strlen($bytes),
                'referencia_tipo' => $referenciaTipo,
                'referencia_id' => $referenciaId,
                'generado_por' => $usuarioId,
                'generado_en' => Carbon::now(),
            ]);
        } catch (Throwable $e) {
            Storage::disk($disco)->delete($ruta);
            throw $e;
        }
    }

    /**
     * Verifica que el archivo almacenado conserve el hash registrado.
     */
    public function verificarIntegridad(DocumentoGenerado $documento): bool
    {
        $bytes = Storage::disk($documento->disco)->get($documento->ruta);

        return $bytes !== null && hash_equals($documento->hash_sha256, hash('sha256', $bytes));
    }
}
