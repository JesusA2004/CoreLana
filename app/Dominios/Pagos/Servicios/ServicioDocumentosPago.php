<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Pagos\Enums\EstadoLoteDocumentos;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\DocumentoPago;
use App\Dominios\Pagos\Modelos\LoteDocumentosPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Trabajos\GenerarLoteDocumentosPago;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\OpcionesPdf;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Estado de cuenta e historial de pagos en PDF (Browsershot vía GeneradorPdf).
 *  - Síncrono (un crédito): los datos se calculan, se obtiene su huella (sha256 del JSON canónico) y,
 *    si ya existe un PDF con ese contenido (documentos_pago), se devuelve sin volver a renderizar.
 *  - Lote: job en la cola 'documentos' que genera los PDF y los empaqueta en un ZIP con progreso.
 * Todo importe sale de saldos_credito / conceptos_cuota / movimientos_credito (sin cálculo propio).
 */
final class ServicioDocumentosPago
{
    public const TIPOS = ['estado_cuenta', 'historial'];

    public const VISTAS = ['estado_cuenta' => 'pdf.pagos.estado_cuenta', 'historial' => 'pdf.pagos.historial'];

    public function __construct(
        private readonly ConstructorComprobante $constructor,
        private readonly MarcaEmpresa $marca,
        private readonly FechaNegocio $fechas,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return array{pdf: string, sha256: string, nombre: string, cache: bool}
     */
    public function pdf(string $tipo, Credito $credito, ?string $desde, ?string $hasta, ?User $usuario): array
    {
        $datos = $this->datos($tipo, $credito, $desde, $hasta);
        $hash = hash('sha256', (string) json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $nombre = $tipo.'_'.$credito->numero_contrato.'.pdf';

        /** @var DocumentoPago|null $cache */
        $cache = DocumentoPago::query()->where('tipo', $tipo)->where('credito_id', $credito->id)->where('hash_contenido', $hash)->first();
        if ($cache !== null) {
            $bytes = Storage::disk($cache->disco)->get($cache->ruta);
            if ($bytes !== null && hash_equals($cache->pdf_sha256, hash('sha256', $bytes))) {
                return ['pdf' => $bytes, 'sha256' => $cache->pdf_sha256, 'nombre' => $nombre, 'cache' => true];
            }
        }

        $bytes = app(GeneradorPdf::class)->renderizar(self::VISTAS[$tipo], $datos + $this->presentacion(), OpcionesPdf::carta());
        $sha = hash('sha256', $bytes);
        $disco = (string) config('documentos.disco', 'local');
        $ruta = AlmacenDocumentos::ruta('pagos', $tipo, $credito->uuid, $hash.'.pdf');
        Storage::disk($disco)->put($ruta, $bytes);
        DB::transaction(function () use ($tipo, $credito, $hash, $disco, $ruta, $sha, $usuario) {
            DocumentoPago::query()->upsert([[
                'empresa_id' => $this->contexto->idRequerido(), 'tipo' => $tipo, 'credito_id' => $credito->id, 'hash_contenido' => $hash,
                'disco' => $disco, 'ruta' => $ruta, 'pdf_sha256' => $sha, 'generado_por' => $usuario?->id,
            ]], ['empresa_id', 'tipo', 'credito_id', 'hash_contenido'], ['disco', 'ruta', 'pdf_sha256']);
            $this->auditoria->registrar('pagos.'.$tipo.'.generado', $credito, null, ['hash' => $hash, 'pdf_sha256' => $sha]);
        });

        return ['pdf' => $bytes, 'sha256' => $sha, 'nombre' => $nombre, 'cache' => false];
    }

    /** @return array<string, mixed> */
    public function datos(string $tipo, Credito $credito, ?string $desde, ?string $hasta): array
    {
        return match ($tipo) {
            'estado_cuenta' => $this->datosEstadoCuenta($credito, $desde, $hasta),
            'historial' => $this->datosHistorial($credito),
            default => throw new ErrorPago('tipo_invalido', 'Tipo de documento inválido.'),
        };
    }

    /**
     * Estado de cuenta del periodo [desde, hasta] (por omisión: del desembolso a hoy).
     *
     * @return array<string, mixed>
     */
    public function datosEstadoCuenta(Credito $credito, ?string $desde, ?string $hasta): array
    {
        $hoy = $this->fechas->hoy();
        $fin = $hasta !== null ? FechaNegocio::de($hasta) : $hoy;
        $inicio = $desde !== null ? FechaNegocio::de($desde) : ($credito->fecha_desembolso ?? $fin->startOfMonth());
        if ($inicio->greaterThan($fin)) {
            throw new ErrorPago('periodo_invalido', 'La fecha inicial del periodo es posterior a la final.');
        }
        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->first();
        $cat = DB::table('condiciones_aprobadas')->where('id', $credito->condiciones_aprobadas_id)->value('cat_porcentaje');

        // Movimientos del periodo con saldo corrido (Σ efectos del libro: cargo +, pago/condonación −, ajuste ±).
        $efecto = "SUM(CASE d.efecto WHEN 'cargo' THEN d.monto WHEN 'ajuste' THEN d.monto WHEN 'pago' THEN -d.monto WHEN 'condonacion' THEN -d.monto ELSE 0 END)";
        $saldoInicial = (string) (DB::table('detalles_movimiento_credito as d')->join('movimientos_credito as m', 'm.id', '=', 'd.movimiento_id')
            ->where('m.credito_id', $credito->id)->where('m.fecha_valor', '<', $inicio->toDateString())
            ->selectRaw("COALESCE({$efecto}, 0)::text AS s")->value('s') ?? '0');
        $filas = DB::table('movimientos_credito as m')->leftJoin('detalles_movimiento_credito as d', 'd.movimiento_id', '=', 'm.id')
            ->where('m.credito_id', $credito->id)->whereBetween('m.fecha_valor', [$inicio->toDateString(), $fin->toDateString()])
            ->groupBy('m.id', 'm.tipo', 'm.fecha_valor', 'm.origen_tipo', 'm.origen_uuid', 'm.monto')
            ->orderBy('m.fecha_valor')->orderBy('m.id')
            ->selectRaw("m.id, m.tipo, m.fecha_valor, m.origen_tipo, m.origen_uuid, m.monto::text AS monto, COALESCE({$efecto}, 0)::text AS neto,
                COALESCE(SUM(CASE WHEN d.efecto = 'saldo_a_favor' THEN d.monto ELSE 0 END), 0)::text AS a_favor")
            ->get();
        $folios = Pago::query()->whereIn('uuid', $filas->where('origen_tipo', 'pago')->pluck('origen_uuid')->filter()->all())->pluck('folio', 'uuid')->all();
        $corrido = Decimal::monto($saldoInicial);
        $movimientos = [];
        foreach ($filas as $f) {
            $neto = Decimal::monto((string) $f->neto);
            $corrido = $corrido->plus($neto);
            $movimientos[] = [
                'fecha' => substr((string) $f->fecha_valor, 0, 10),
                'descripcion' => self::descripcionMovimiento((string) $f->tipo, isset($folios[$f->origen_uuid]) ? (string) $folios[$f->origen_uuid] : null),
                'cargo' => $neto->isPositive() ? (string) $neto : null,
                'abono' => $neto->isNegative() ? (string) $neto->negated() : null,
                'saldo_a_favor' => Decimal::monto((string) $f->a_favor)->isZero() ? null : Decimal::texto((string) $f->a_favor),
                'saldo' => (string) $corrido,
            ];
        }

        $cuotas = [];
        $proximos = [];
        $filasCuotas = DB::table('cuotas as cu')->join('conceptos_cuota as cc', 'cc.cuota_id', '=', 'cu.id')
            ->where('cu.credito_id', $credito->id)->where('cu.vigente', true)
            ->groupBy('cu.id', 'cu.numero', 'cu.fecha_vencimiento', 'cu.estado')->orderBy('cu.numero')
            ->selectRaw('cu.numero, cu.fecha_vencimiento, cu.estado, SUM(cc.monto_programado)::text AS programado, SUM(cc.pagado)::text AS pagado,
                SUM(cc.condonado)::text AS condonado, SUM(cc.saldo)::text AS saldo')->get();
        foreach ($filasCuotas as $c) {
            $vencimiento = FechaNegocio::de((string) $c->fecha_vencimiento);
            $saldoCuota = Decimal::monto((string) $c->saldo);
            $atraso = $saldoCuota->isPositive() && $vencimiento->lessThan($hoy) ? (int) $vencimiento->diffInDays($hoy) : 0;
            $fila = [
                'numero' => (int) $c->numero,
                'fecha_vencimiento' => $vencimiento->toDateString(),
                'programado' => Decimal::texto((string) $c->programado),
                'pagado' => Decimal::texto((string) $c->pagado),
                'condonado' => Decimal::texto((string) $c->condonado),
                'saldo' => (string) $saldoCuota,
                'estado' => (string) $c->estado,
                'dias_atraso' => $atraso,
            ];
            $cuotas[] = $fila;
            if ($saldoCuota->isPositive() && ! $vencimiento->lessThan($hoy) && count($proximos) < 3) {
                $proximos[] = $fila;
            }
        }

        $personaNombre = DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo');
        $producto = DB::table('productos_crediticios')->where('id', $credito->producto_crediticio_id)->value('nombre');

        return [
            'tipo' => 'estado_cuenta',
            'empresa' => $this->constructor->empresa(),
            'periodo' => ['desde' => $inicio->toDateString(), 'hasta' => $fin->toDateString(), 'fecha_corte' => $fin->toDateString()],
            'cliente' => ['nombre' => is_string($personaNombre) ? $personaNombre : null, 'numero' => DB::table('clientes')->where('id', $credito->cliente_id)->value('numero_cliente')],
            'credito' => [
                'uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'producto' => is_string($producto) ? $producto : null,
                'monto' => (string) $credito->monto,
                'tasa_anual' => (string) $credito->tasa_anual,
                'tasa_moratoria_anual' => (string) $credito->tasa_moratoria_anual,
                'frecuencia' => $credito->frecuencia->value,
                'plazo' => $credito->plazo,
                'fecha_desembolso' => $credito->fecha_desembolso?->toDateString(),
                'fecha_vencimiento' => $credito->fecha_vencimiento?->toDateString(),
                'estado' => $credito->estado->value,
                'cat' => $cat !== null ? (string) $cat : null,
            ],
            'saldos' => $saldo === null ? null : [
                'capital' => (string) $saldo->saldo_capital,
                'interes' => (string) $saldo->saldo_interes,
                'iva_interes' => (string) $saldo->saldo_iva_interes,
                'moratorio' => (string) $saldo->saldo_moratorio,
                'iva_moratorio' => (string) $saldo->saldo_iva_moratorio,
                'cargos' => (string) $saldo->saldo_cargos->plus($saldo->saldo_iva_cargos),
                'seguros' => (string) $saldo->saldo_seguros->plus($saldo->saldo_iva_seguros),
                'total' => (string) $saldo->saldo_total,
                'saldo_a_favor' => (string) $saldo->saldo_a_favor,
                'total_pagado' => (string) $saldo->total_pagado,
                'dias_atraso' => $saldo->dias_atraso,
            ],
            'saldo_inicial' => (string) Decimal::monto($saldoInicial),
            'movimientos' => $movimientos,
            'cuotas' => $cuotas,
            'proximos_vencimientos' => $proximos,
            'deposito' => $this->constructor->deposito($credito),
            'leyendas' => $this->marca->leyendas('pagos.estado_cuenta.leyendas', MarcaEmpresa::LEYENDAS_ESTADO_CUENTA),
            'une' => $this->marca->texto('pagos.une.datos'),
        ];
    }

    /** @return array<string, mixed> */
    public function datosHistorial(Credito $credito): array
    {
        $pagos = Pago::query()->where('credito_id', $credito->id)->orderBy('fecha_valor')->orderBy('id')
            ->with('recibo:id,pago_id,folio,uuid')->get();
        $filas = [];
        $total = Decimal::monto(0);
        foreach ($pagos as $p) {
            $vigente = $p->estado->estaAplicado();
            if ($vigente) {
                $total = $total->plus($p->monto);
            }
            $filas[] = [
                'folio' => $p->folio,
                'fecha_valor' => $p->fecha_valor->toDateString(),
                'monto' => (string) $p->monto,
                'aplicado' => $p->monto_aplicado !== null ? (string) $p->monto_aplicado : null,
                'saldo_a_favor' => $p->saldo_a_favor !== null && ! $p->saldo_a_favor->isZero() ? (string) $p->saldo_a_favor : null,
                'estado' => $p->estado->value,
                'canal' => $p->canal->value,
                'recibo' => $p->recibo?->folio,
                'saldo_posterior' => $p->saldo_posterior !== null ? (string) $p->saldo_posterior : null,
            ];
        }
        $persona = DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo');

        return [
            'tipo' => 'historial',
            'empresa' => $this->constructor->empresa(),
            'fecha' => $this->fechas->hoy()->toDateString(),
            'cliente' => ['nombre' => is_string($persona) ? $persona : null],
            'credito' => ['uuid' => $credito->uuid, 'numero_contrato' => $credito->numero_contrato, 'monto' => (string) $credito->monto],
            'pagos' => $filas,
            'total_pagado' => (string) $total,
            'saldo_actual' => (string) $this->constructor->saldoTotal($credito),
        ];
    }

    /**
     * @param  list<string>  $creditoUuids
     */
    public function solicitarLote(string $tipo, array $creditoUuids, ?string $desde, ?string $hasta, User $usuario): LoteDocumentosPago
    {
        if (! in_array($tipo, self::TIPOS, true)) {
            throw new ErrorPago('tipo_invalido', 'Tipo de documento inválido.');
        }
        $creditoUuids = array_values(array_unique($creditoUuids));
        if ($creditoUuids === [] || count($creditoUuids) > 2000) {
            throw new ErrorPago('lote_invalido', 'Indique entre 1 y 2000 créditos.');
        }
        $lote = DB::transaction(function () use ($tipo, $creditoUuids, $desde, $hasta, $usuario) {
            $lote = LoteDocumentosPago::query()->create([
                'tipo' => $tipo,
                'parametros' => ['creditos' => $creditoUuids, 'desde' => $desde, 'hasta' => $hasta],
                'estado' => EstadoLoteDocumentos::Pendiente,
                'total' => count($creditoUuids),
                'solicitado_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('pagos.lote_documentos.solicitado', $lote, null, ['tipo' => $tipo, 'total' => count($creditoUuids)]);

            return $lote;
        });
        GenerarLoteDocumentosPago::dispatch($this->contexto->idRequerido(), $lote->id);

        return $lote;
    }

    public function procesarLote(int $loteId): void
    {
        /** @var LoteDocumentosPago $lote */
        $lote = LoteDocumentosPago::query()->findOrFail($loteId);
        if ($lote->estado === EstadoLoteDocumentos::Terminado) {
            return;
        }
        $lote->forceFill(['estado' => EstadoLoteDocumentos::Procesando, 'procesados' => 0])->save();
        $usuario = User::query()->find($lote->solicitado_por);
        $temporal = tempnam(sys_get_temp_dir(), 'lote_pagos_') ?: throw new ErrorPago('lote_fallido', 'Sin archivo temporal.');
        $zip = new ZipArchive;
        if ($zip->open($temporal, ZipArchive::OVERWRITE) !== true) {
            throw new ErrorPago('lote_fallido', 'No fue posible crear el ZIP.');
        }
        $parametros = $lote->parametros;
        $procesados = 0;
        foreach (array_chunk((array) ($parametros['creditos'] ?? []), 100) as $uuids) {
            foreach (Credito::query()->whereIn('uuid', $uuids)->orderBy('id')->get() as $credito) {
                $documento = $this->pdf($lote->tipo, $credito, $parametros['desde'] ?? null, $parametros['hasta'] ?? null, $usuario);
                $zip->addFromString($documento['nombre'], $documento['pdf']);
                $procesados++;
                if ($procesados % 10 === 0) {
                    $lote->forceFill(['procesados' => $procesados])->save();
                }
            }
        }
        $zip->close();
        $disco = (string) config('documentos.disco', 'local');
        $ruta = AlmacenDocumentos::ruta('pagos', 'lotes', $lote->uuid.'.zip');
        $contenido = file_get_contents($temporal);
        @unlink($temporal);
        Storage::disk($disco)->put($ruta, $contenido === false ? '' : $contenido);
        $lote->forceFill([
            'estado' => EstadoLoteDocumentos::Terminado, 'procesados' => $procesados, 'total' => max($lote->total, $procesados),
            'disco' => $disco, 'ruta_zip' => $ruta, 'terminado_en' => CarbonImmutable::now(),
        ])->save();
    }

    public function marcarLoteFallido(int $loteId, string $error): void
    {
        LoteDocumentosPago::query()->whereKey($loteId)->update(['estado' => EstadoLoteDocumentos::Fallido->value, 'error' => mb_substr($error, 0, 1000)]);
    }

    /** @return array<string, mixed> */
    private function presentacion(): array
    {
        return ['marca' => $this->marca->marca()];
    }

    private static function descripcionMovimiento(string $tipo, ?string $folioPago): string
    {
        return match ($tipo) {
            'desembolso' => 'Disposición del crédito',
            'pago' => 'Pago'.($folioPago !== null ? ' '.$folioPago : ''),
            'cargo' => 'Cargo',
            'moratorio' => 'Interés moratorio',
            'condonacion' => 'Condonación',
            'ajuste' => 'Ajuste',
            'recalculo' => 'Recálculo',
            'reverso' => 'Reverso'.($folioPago !== null ? ' del pago '.$folioPago : ''),
            'liquidacion' => 'Liquidación',
            'castigo' => 'Castigo',
            default => ucfirst(str_replace('_', ' ', $tipo)),
        };
    }
}
