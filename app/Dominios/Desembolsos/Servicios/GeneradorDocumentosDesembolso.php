<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Pagos\Servicios\NumeroALetras;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\FormatoDocumento;
use App\Nucleo\Documentos\OpcionesPdf;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * PDFs del desembolso (Browsershot vía AlmacenDocumentos; plantillas en resources/views/pdf/desembolsos):
 *  - Comprobante de desembolso: folio, contrato, desglose (monto, cada descuento con IVA, neto) en número
 *    y letra, medio (caja / cuenta, clave de rastreo), firmas.
 *  - Tabla de amortización DEFINITIVA: el calendario vigente que generó Créditos al activar con la fecha
 *    real de desembolso (cuota por cuota: capital, interés, IVA, cargos, total y saldo).
 * Cada documento se genera una vez y se reutiliza (documentos_generados es inmutable); la descarga se audita.
 * El importe con letra usa App\Dominios\Pagos\Servicios\NumeroALetras (convertidor único del sistema).
 */
final class GeneradorDocumentosDesembolso
{
    public const TIPO_COMPROBANTE = 'comprobante_desembolso';

    public const TIPO_TABLA = 'tabla_amortizacion_definitiva';

    public function __construct(
        private readonly AlmacenDocumentos $almacen,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
    ) {}

    public function comprobante(Desembolso $d, User $usuario): DocumentoGenerado
    {
        $this->autorizador->verificar($usuario, Permisos::COMPROBANTE_DESCARGAR, $this->solicitud($d)->ambito());

        return $this->unaVez($d, self::TIPO_COMPROBANTE, $usuario, fn () => $this->almacen->generar(
            self::TIPO_COMPROBANTE,
            'pdf.desembolsos.comprobante',
            EncabezadoDocumento::datos('Comprobante de desembolso', $d->folio, $d->dispersado_en) + ['comprobante' => $this->datosComprobante($d)],
            OpcionesPdf::carta(),
            AlmacenDocumentos::ruta('desembolsos', 'comprobantes', $d->folio.'.pdf'),
            $d,
            $usuario->id,
        ));
    }

    public function tablaAmortizacion(Desembolso $d, User $usuario): DocumentoGenerado
    {
        $this->autorizador->verificar($usuario, Permisos::TABLA_AMORTIZACION_DESCARGAR, $this->solicitud($d)->ambito());

        return $this->unaVez($d, self::TIPO_TABLA, $usuario, fn () => $this->almacen->generar(
            self::TIPO_TABLA,
            'pdf.desembolsos.tabla_amortizacion',
            EncabezadoDocumento::datos('Tabla de amortización', $d->folio, $d->dispersado_en) + ['tabla' => $this->datosTabla($d)],
            OpcionesPdf::carta(),
            AlmacenDocumentos::ruta('desembolsos', 'tablas', $d->folio.'.pdf'),
            $d,
            $usuario->id,
        ));
    }

    /**
     * Datos congelados del comprobante (montos formateados como cadena; la vista no calcula).
     *
     * @return array<string, mixed>
     */
    public function datosComprobante(Desembolso $d): array
    {
        $s = $this->solicitud($d);
        /** @var Credito $credito */
        $credito = Credito::query()->findOrFail($d->credito_id);
        $descuentos = DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('id')->get();
        $medio = null;
        if ($d->caja_id !== null) {
            $caja = DB::table('cajas')->where('id', $d->caja_id)->first(['codigo', 'nombre']);
            $medio = $caja !== null ? 'Caja '.$caja->codigo.' · '.$caja->nombre : null;
        } elseif ($d->cuenta_bancaria_id !== null) {
            $medio = 'Cuenta '.DB::table('cuentas_bancarias')->where('id', $d->cuenta_bancaria_id)->value('alias');
        }

        return [
            'credito' => [
                'numero_contrato' => $credito->numero_contrato,
                'producto' => DB::table('productos_crediticios')->where('id', $credito->producto_crediticio_id)->value('nombre'),
                'plazo' => $credito->plazo.' pagos ('.$credito->frecuencia->value.')',
                'tasa_anual' => FormatoDocumento::porcentaje((string) $credito->tasa_anual),
            ],
            'cliente' => [
                'nombre' => (string) DB::table('personas')->where('id', $s->persona_id)->value('nombre_completo'),
                'numero' => DB::table('clientes')->where('id', $s->cliente_id)->value('numero_cliente'),
            ],
            'solicitud_folio' => $s->folio,
            'metodo' => $d->metodo->etiqueta(),
            'medio' => $medio,
            'beneficiario' => $s->metodo->usaBanco() ? $s->beneficiario_nombre : null,
            'clabe' => $s->clabeEnmascarada(),
            'referencia' => $d->referencia_bancaria,
            'clave_rastreo' => $d->clave_rastreo,
            'fecha_valor' => $d->fecha_valor->toDateString(),
            'operado_por' => $d->operado_por !== null ? DB::table('users')->where('id', $d->operado_por)->value('name') : null,
            'monto_credito' => FormatoDocumento::moneda($d->monto_credito),
            'descuentos' => $descuentos->map(fn (DescuentoDesembolso $x) => [
                'descripcion' => $x->descripcion,
                'monto' => FormatoDocumento::moneda($x->monto),
                'iva' => FormatoDocumento::moneda($x->iva),
                'total' => FormatoDocumento::moneda($x->total),
            ])->all(),
            'total_descuentos' => FormatoDocumento::moneda($d->total_descuentos),
            'neto' => FormatoDocumento::moneda($d->monto_neto_entregado),
            'neto_letra' => NumeroALetras::pesos($d->monto_neto_entregado),
            'monto_credito_letra' => NumeroALetras::pesos($d->monto_credito),
            'firmas' => ['Recibí de conformidad: '.(string) DB::table('personas')->where('id', $s->persona_id)->value('nombre_completo'), 'Entregó'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function datosTabla(Desembolso $d): array
    {
        /** @var Credito $credito */
        $credito = Credito::query()->findOrFail($d->credito_id);
        $calendario = $credito->calendario_vigente_id;
        $cuotas = DB::table('cuotas')->where('credito_id', $credito->id)->where('calendario_pago_id', $calendario)->orderBy('numero')
            ->get(['id', 'numero', 'fecha_vencimiento', 'saldo_capital_final']);
        $conceptos = DB::table('conceptos_cuota')->whereIn('cuota_id', $cuotas->pluck('id')->all())
            ->groupBy('cuota_id')
            ->selectRaw("cuota_id,
                COALESCE(SUM(monto_programado) FILTER (WHERE categoria = 'capital'), 0) AS capital,
                COALESCE(SUM(monto_programado) FILTER (WHERE categoria = 'interes_ordinario'), 0) AS interes,
                COALESCE(SUM(monto_programado) FILTER (WHERE categoria LIKE 'iva\\_%'), 0) AS iva,
                COALESCE(SUM(monto_programado) FILTER (WHERE categoria NOT IN ('capital','interes_ordinario') AND categoria NOT LIKE 'iva\\_%'), 0) AS cargos,
                COALESCE(SUM(monto_programado), 0) AS total")
            ->get()->keyBy('cuota_id');
        $totales = ['capital' => Decimal::cero(), 'interes' => Decimal::cero(), 'iva' => Decimal::cero(), 'cargos' => Decimal::cero(), 'total' => Decimal::cero()];
        $renglones = [];
        foreach ($cuotas as $q) {
            $c = $conceptos->get($q->id);
            $valores = [];
            foreach (array_keys($totales) as $k) {
                $v = Decimal::monto((string) ($c->{$k} ?? '0'));
                $totales[$k] = $totales[$k]->plus($v);
                $valores[$k] = FormatoDocumento::moneda($v);
            }
            $renglones[] = ['numero' => (int) $q->numero, 'fecha' => substr((string) $q->fecha_vencimiento, 0, 10), 'saldo' => FormatoDocumento::moneda((string) $q->saldo_capital_final)] + $valores;
        }

        return [
            'numero_contrato' => $credito->numero_contrato,
            'cliente' => (string) DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo'),
            'monto' => FormatoDocumento::moneda($credito->principal),
            'tasa_anual' => FormatoDocumento::porcentaje((string) $credito->tasa_anual),
            'frecuencia' => $credito->frecuencia->value,
            'plazo' => $credito->plazo,
            'fecha_desembolso' => $credito->fecha_desembolso?->toDateString(),
            'renglones' => $renglones,
            'totales' => array_map(fn (BigDecimal $v) => FormatoDocumento::moneda($v), $totales),
        ];
    }

    /**
     * @param  callable(): DocumentoGenerado  $generar
     */
    private function unaVez(Desembolso $d, string $tipo, User $usuario, callable $generar): DocumentoGenerado
    {
        /** @var DocumentoGenerado|null $existente */
        $existente = DocumentoGenerado::query()->where('tipo', $tipo)->where('referencia_tipo', $d->getMorphClass())->where('referencia_id', $d->id)->first();
        $documento = $existente ?? $generar();
        $this->auditoria->registrar('desembolsos.documento.descargar', $d, null, null, ['tipo' => $tipo, 'documento_uuid' => $documento->uuid]);

        return $documento;
    }

    private function solicitud(Desembolso $d): SolicitudDesembolso
    {
        /** @var SolicitudDesembolso $s */
        $s = SolicitudDesembolso::query()->findOrFail($d->solicitud_desembolso_id);

        return $s;
    }
}
