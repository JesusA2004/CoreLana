<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\TipoComprobanteCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\ReimpresionComprobanteCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\OpcionesPdf;
use App\Nucleo\Folios\Folios;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Comprobantes de caja: folio consecutivo por SUCURSAL (serie `comprobante_caja`, ámbito
 * `sucursal-<id>`), contenido congelado (jsonb inmutable) y bitácora de reimpresiones.
 *
 * PDF: App\Nucleo\Documentos\GeneradorPdf con la vista resources/views/pdf/caja/comprobante.blade.php,
 * generado bajo demanda a partir del contenido congelado (no se almacena: es reproducible).
 */
final class ServicioComprobantesCaja
{
    private const TIPOS_DOCUMENTO = [
        'sesiones_caja' => 'sesion_caja',
        'arqueos_caja' => 'arqueo_caja',
        'cortes_caja' => 'corte_caja',
        'transferencias_caja' => 'transferencia_caja',
        'entregas_efectivo' => 'entrega_efectivo',
    ];

    private const TITULOS = [
        'apertura' => 'Comprobante de apertura de caja',
        'arqueo' => 'Comprobante de arqueo de caja',
        'corte_parcial' => 'Corte parcial de caja',
        'cierre' => 'Corte final y cierre de caja',
        'transferencia_envio' => 'Envío de transferencia de efectivo',
        'transferencia_recepcion' => 'Recepción de transferencia de efectivo',
        'transferencia_rechazo' => 'Rechazo de transferencia de efectivo',
        'entrega_efectivo' => 'Entrega de efectivo a coordinadora',
        'recepcion_entrega' => 'Recepción de efectivo (resguardo)',
    ];

    public function __construct(
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly GeneradorPdf $generador,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Solo escalares/arrays; montos como cadena.
     */
    public function emitir(TipoComprobanteCaja $tipo, Caja $caja, ?SesionCaja $sesion, Model $documento, array $datos, User $emisor): ComprobanteCaja
    {
        ServicioCaja::exigirTransaccion();

        $folio = $this->folios->siguiente('comprobante_caja', 'sucursal-'.$caja->sucursal_id, 'CC-', 8);
        $ahora = Carbon::now();

        return ComprobanteCaja::query()->create([
            'sucursal_id' => $caja->sucursal_id,
            'caja_id' => $caja->id,
            'sesion_id' => $sesion?->id,
            'tipo' => $tipo,
            'folio' => $folio,
            'documento_tipo' => self::TIPOS_DOCUMENTO[$documento->getTable()] ?? $documento->getTable(),
            'documento_id' => (int) $documento->getKey(),
            'datos' => [
                'tipo' => $tipo->value,
                'folio' => $folio,
                'caja' => ['uuid' => $caja->uuid, 'codigo' => $caja->codigo, 'nombre' => $caja->nombre],
                'sesion' => $sesion !== null ? ['uuid' => $sesion->uuid, 'folio' => $sesion->folio, 'fecha_operativa' => $sesion->fecha_operativa->toDateString()] : null,
                'emitido_por' => ['uuid' => $emisor->uuid, 'nombre' => $emisor->name],
                'emitido_en' => $ahora->toIso8601String(),
            ] + $datos,
            'emitido_por' => $emisor->id,
            'emitido_en' => $ahora,
        ]);
    }

    /**
     * PDF del comprobante (contenido congelado; misma entrada ⇒ mismo documento). En una
     * reimpresión lleva la leyenda "REIMPRESIÓN n" en el encabezado y en el pie de cada página.
     */
    public function pdf(ComprobanteCaja $comprobante, ?int $reimpresion = null): string
    {
        $leyenda = $reimpresion !== null ? "REIMPRESIÓN {$reimpresion}" : null;
        $datos = EncabezadoDocumento::datos(self::TITULOS[$comprobante->tipo->value], $comprobante->folio, Carbon::instance($comprobante->emitido_en), $leyenda)
            + ['comprobante' => $comprobante->datos];

        return $this->generador->renderizar('pdf.caja.comprobante', $datos, OpcionesPdf::carta($leyenda));
    }

    /**
     * Registra una reimpresión (numerada por comprobante) y devuelve [comprobante, número].
     *
     * @return array{0: ComprobanteCaja, 1: int}
     */
    public function reimprimir(string $comprobanteUuid, User $usuario, string $motivo): array
    {
        return DB::transaction(function () use ($comprobanteUuid, $usuario, $motivo) {
            $comprobante = ComprobanteCaja::query()->where('uuid', $comprobanteUuid)->lockForUpdate()->first()
                ?? throw new ErrorCaja('comprobante_no_encontrado', 'Comprobante no encontrado.', null, 404);

            $numero = (int) ReimpresionComprobanteCaja::query()->where('comprobante_id', $comprobante->id)->max('numero') + 1;
            ReimpresionComprobanteCaja::query()->create([
                'comprobante_id' => $comprobante->id,
                'numero' => $numero,
                'usuario_id' => $usuario->id,
                'motivo' => mb_substr($motivo, 0, 500),
                'registrado_en' => Carbon::now(),
            ]);

            $this->auditoria->registrar('caja.comprobante.reimprimir', $comprobante, null, ['numero' => $numero], ['motivo' => $motivo]);

            return [$comprobante, $numero];
        });
    }
}
