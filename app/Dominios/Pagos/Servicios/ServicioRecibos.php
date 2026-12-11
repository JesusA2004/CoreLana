<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Datos\DatosComprobantePago;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Modelos\ReimpresionRecibo;
use App\Dominios\Pagos\Trabajos\GenerarPdfRecibo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\OpcionesPdf;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Recibos oficiales: el registro (folio + fotografía de datos) se crea en la transacción del pago;
 * el PDF (Browsershot) se genera en la cola 'documentos' y se registra UNA vez (sha256). Cada
 * reimpresión queda en reimpresiones_recibo y el PDF lleva la marca «REIMPRESIÓN n».
 */
final class ServicioRecibos
{
    public const SERIE = 'recibo_pago';

    public const VISTA = 'pdf.pagos.recibo';

    public function __construct(
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ConstructorComprobante $constructor,
        private readonly MarcaEmpresa $marca,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /** Emite (idempotente) el recibo del pago aplicado. Requiere transacción abierta. */
    public function emitir(Pago $pago, Credito $credito, ?User $usuario): Recibo
    {
        /** @var Recibo|null $existente */
        $existente = Recibo::query()->where('pago_id', $pago->id)->first();
        if ($existente !== null) {
            return $existente;
        }

        $uuid = (string) Str::uuid7();
        $ambito = (string) ($pago->sucursal_id ?? 0);
        $folio = $this->folios->siguiente(self::SERIE, $ambito, 'R'.$ambito.'-', 8);
        $ahora = CarbonImmutable::now();
        $recibo = new Recibo([
            'pago_id' => $pago->id,
            'folio' => $folio,
            'version' => 1,
            'monto' => $pago->monto,
            'datos' => $this->constructor->datosRecibo($pago, $credito, $uuid, $folio, $ahora),
            'emitido_en' => $ahora,
            'emitido_por' => $usuario?->id,
        ]);
        $recibo->uuid = $uuid;
        $recibo->save();

        $this->auditoria->registrar('pagos.recibo.emitido', $recibo, null, ['folio' => $folio, 'monto' => (string) $pago->monto], ['pago_uuid' => $pago->uuid]);
        $this->outbox->registrar('pagos.recibo_emitido', 'recibo', $recibo->id, [
            'recibo_uuid' => $recibo->uuid,
            'folio' => $folio,
            'pago_uuid' => $pago->uuid,
            'credito_uuid' => $credito->uuid,
            'monto' => (string) $pago->monto,
            'cliente_persona_id' => $credito->persona_id,
        ]);
        GenerarPdfRecibo::dispatch($this->contexto->idRequerido(), $recibo->id)->afterCommit();

        return $recibo;
    }

    /**
     * Genera y registra el PDF del recibo si aún no existe (idempotente). Devuelve el recibo actualizado.
     */
    public function generarPdf(int $reciboId): Recibo
    {
        return DB::transaction(function () use ($reciboId) {
            /** @var Recibo $recibo */
            $recibo = Recibo::query()->whereKey($reciboId)->lockForUpdate()->firstOrFail();
            if ($recibo->pdf_ruta !== null) {
                return $recibo;
            }
            $ruta = AlmacenDocumentos::ruta('pagos', 'recibos', $recibo->uuid.'.pdf');
            $documento = app(AlmacenDocumentos::class)->generar('recibo_pago', self::VISTA, $this->datosVista($recibo, null), $this->opciones(), $ruta, $recibo, $recibo->emitido_por);
            $recibo->forceFill([
                'pdf_disco' => $documento->disco,
                'pdf_ruta' => $documento->ruta,
                'pdf_sha256' => $documento->hash_sha256,
                'pdf_generado_en' => CarbonImmutable::now(),
            ])->save();

            return $recibo;
        });
    }

    /** Bytes del PDF original (lo genera si la cola aún no lo hizo). */
    public function pdf(Recibo $recibo): string
    {
        if ($recibo->pdf_ruta === null) {
            $recibo = $this->generarPdf($recibo->id);
        }
        $bytes = Storage::disk((string) $recibo->pdf_disco)->get((string) $recibo->pdf_ruta);
        if ($bytes === null || ! hash_equals((string) $recibo->pdf_sha256, hash('sha256', $bytes))) {
            throw new ErrorPago('recibo_integridad', 'El PDF almacenado del recibo no coincide con su huella.', null, 500);
        }

        return $bytes;
    }

    /**
     * Reimpresión (PDF con marca «REIMPRESIÓN n» o ticket): registra la bitácora y devuelve el número.
     *
     * @return array{numero: int, pdf: string|null, comprobante: DatosComprobantePago}
     */
    public function reimprimir(Recibo $recibo, User $usuario, string $formato = 'pdf', ?string $motivo = null, ?int $dispositivoId = null): array
    {
        if (! in_array($formato, ['pdf', 'ticket'], true)) {
            throw new ErrorPago('formato_invalido', 'Formato de reimpresión inválido (pdf | ticket).');
        }

        return DB::transaction(function () use ($recibo, $usuario, $formato, $motivo, $dispositivoId) {
            // Serializa reimpresiones del mismo recibo (numeración sin huecos).
            Recibo::query()->whereKey($recibo->id)->lockForUpdate()->firstOrFail();
            $numero = (int) ReimpresionRecibo::query()->where('recibo_id', $recibo->id)->max('numero') + 1;
            $pdf = $formato === 'pdf' ? app(GeneradorPdf::class)->renderizar(self::VISTA, $this->datosVista($recibo, $numero), $this->opciones()) : null;
            ReimpresionRecibo::query()->create([
                'recibo_id' => $recibo->id,
                'numero' => $numero,
                'formato' => $formato,
                'usuario_id' => $usuario->id,
                'dispositivo_id' => $dispositivoId,
                'motivo' => $motivo !== null ? mb_substr($motivo, 0, 300) : null,
                'pdf_sha256' => $pdf !== null ? hash('sha256', $pdf) : null,
            ]);
            $this->auditoria->registrar('pagos.recibo.reimpreso', $recibo, null, ['numero' => $numero, 'formato' => $formato], ['motivo' => $motivo]);
            /** @var Pago $pago */
            $pago = Pago::query()->findOrFail($recibo->pago_id);

            return ['numero' => $numero, 'pdf' => $pdf, 'comprobante' => $this->constructor->comprobante($pago, $numero)];
        });
    }

    /**
     * Datos para la vista Blade (fotografía + marca + QR + reimpresión + estado vigente).
     *
     * @return array<string, mixed>
     */
    public function datosVista(Recibo $recibo, ?int $reimpresion): array
    {
        $estado = Pago::query()->whereKey($recibo->pago_id)->value('estado');
        $datos = $recibo->datos;

        return $datos + [
            'marca' => $this->marca->marca(),
            'leyendas' => $this->marca->leyendas('pagos.recibo.leyendas', MarcaEmpresa::LEYENDAS_RECIBO),
            'qr_svg' => CodigoQr::svg((string) ($datos['url_validacion'] ?? $recibo->uuid)),
            'reimpresion' => $reimpresion,
            'reversado' => ($estado instanceof EstadoPago ? $estado->value : $estado) === EstadoPago::Reversado->value,
        ];
    }

    private function opciones(): OpcionesPdf
    {
        return new OpcionesPdf(formato: 'Letter', margenSuperior: 12, margenDerecho: 12, margenInferior: 14, margenIzquierdo: 12, numerarPaginas: false);
    }
}
