<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\SimulacionReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\FormatoDocumento;
use App\Nucleo\Documentos\OpcionesPdf;

/**
 * PDFs de marca (Browsershot vía AlmacenDocumentos): convenio de reestructura/renovación y simulación
 * comparativa. La vista no calcula: recibe cadenas ya formateadas desde la simulación inmutable.
 * Cláusulas configurables por empresa (politicas_reestructura.clausulas_convenio) con marcadores
 * seguros {{marcador}}: solo se sustituyen los de la lista blanca, el resto se elimina, y la vista
 * escapa el texto final (sin HTML del usuario).
 */
final class DocumentosReestructura
{
    public const MARCADORES = ['cliente', 'empresa', 'numero_contrato', 'fecha', 'nuevo_principal', 'plazo', 'frecuencia', 'tasa', 'cat', 'folio'];

    public function __construct(
        private readonly AlmacenDocumentos $almacen,
        private readonly Auditoria $auditoria,
    ) {}

    public function convenio(SolicitudReestructura $s, ?int $usuarioId): DocumentoGenerado
    {
        if (! in_array($s->estado, [EstadoSolicitudReestructura::Autorizada, EstadoSolicitudReestructura::Aplicada], true)) {
            throw new ErrorReestructura('convenio_no_disponible', 'El convenio solo se genera para solicitudes autorizadas o aplicadas.', ['estado' => $s->estado->value], 409);
        }
        $sim = $s->simulacionVigente ?? throw new ErrorReestructura('sin_simulacion', 'La solicitud no tiene simulación.', null, 409);
        $titulo = match ($s->tipo) {
            TipoReestructura::Reestructura => 'Convenio de reestructura',
            TipoReestructura::Renovacion => 'Convenio de renovación',
            TipoReestructura::Refinanciamiento => 'Convenio de refinanciamiento',
            TipoReestructura::Unificacion => 'Convenio de unificación de créditos',
            TipoReestructura::Condonacion => 'Convenio de quita',
            TipoReestructura::Castigo => throw new ErrorReestructura('convenio_no_aplica', 'El castigo es un registro interno: no genera convenio con el cliente.', null, 409),
        };
        $base = EncabezadoDocumento::datos($titulo, $s->folio);
        $datos = $base + $this->datos($s, $sim);
        $datos['clausulas'] = $this->clausulas($s, $datos, $base['empresa']['razon_social']);
        $doc = $this->almacen->generar('convenio_reestructura', 'pdf.reestructuras.convenio', $datos, OpcionesPdf::carta(),
            AlmacenDocumentos::ruta('reestructuras', 'convenios', $s->folio.'.pdf'), $s, $usuarioId);
        $this->auditoria->registrar('reestructuras.convenio.generado', $s, null, ['documento_uuid' => $doc->uuid, 'hash' => $doc->hash_sha256]);

        return $doc;
    }

    public function simulacion(SolicitudReestructura $s, SimulacionReestructura $sim, ?int $usuarioId): DocumentoGenerado
    {
        $datos = EncabezadoDocumento::datos('Simulación de '.mb_strtolower($s->tipo->etiqueta()), $s->folio.'-S'.$sim->numero,
            null, 'Simulación informativa: no constituye oferta vinculante; sujeta a autorización.') + $this->datos($s, $sim);

        return $this->almacen->generar('simulacion_reestructura', 'pdf.reestructuras.simulacion', $datos, OpcionesPdf::carta(),
            AlmacenDocumentos::ruta('reestructuras', 'simulaciones', $s->folio.'-'.$sim->numero.'.pdf'), $sim, $usuarioId);
    }

    /** @return array<string, mixed> */
    private function datos(SolicitudReestructura $s, SimulacionReestructura $sim): array
    {
        $s->loadMissing('persona');
        $n = $sim->condiciones_nuevas;
        $anteriores = [];
        foreach ($sim->condiciones_anteriores['creditos'] ?? [] as $c) {
            $anteriores[] = [
                'numero_contrato' => (string) $c['numero_contrato'],
                'estado' => (string) $c['estado'],
                'tasa' => FormatoDocumento::porcentaje((string) $c['tasa_anual']),
                'frecuencia' => (string) $c['frecuencia'],
                'cuotas' => (string) $c['numero_cuotas'],
                'cuotas_pendientes' => (string) ($c['cuotas_pendientes'] ?? ''),
                'cuota' => FormatoDocumento::moneda($c['cuota'] ?? null),
                'saldo_capital' => FormatoDocumento::moneda($c['saldo_capital'] ?? null),
                'dias_vencido' => (string) $c['dias_vencido'],
                'fecha_vencimiento' => (string) ($c['fecha_vencimiento'] ?? ''),
            ];
        }
        $saldos = [];
        foreach ($sim->saldo_actual['creditos'] ?? [] as $c) {
            $saldos[] = [
                'numero_contrato' => (string) $c['numero_contrato'],
                'conceptos' => array_map(fn ($v) => FormatoDocumento::moneda((string) $v), $c['saldos'] ?? []),
                'liquidacion' => FormatoDocumento::moneda((string) $c['cotizacion']['total']),
            ];
        }
        $tabla = [];
        foreach ($sim->tabla_nueva['cuotas'] ?? [] as $r) {
            $tabla[] = [
                'numero' => (string) $r['numero'], 'fecha' => (string) $r['fecha_vencimiento'],
                'capital' => FormatoDocumento::numero($r['capital']), 'interes' => FormatoDocumento::numero($r['interes']),
                'iva' => FormatoDocumento::numero($r['iva_interes']), 'otros' => FormatoDocumento::numero($r['otros']),
                'total' => FormatoDocumento::numero($r['total']), 'saldo' => FormatoDocumento::numero($r['saldo_final']),
            ];
        }
        $tot = $sim->tabla_nueva['totales'] ?? null;

        return [
            'solicitud' => [
                'folio' => $s->folio,
                'tipo' => $s->tipo->value,
                'tipo_etiqueta' => $s->tipo->etiqueta(),
                'cliente' => $s->persona->nombre_completo,
                'motivo' => $s->motivo,
                'fecha_efectiva' => $s->fecha_efectiva->format('d/m/Y'),
            ],
            'anteriores' => $anteriores,
            'saldos' => $saldos,
            'nuevas' => [
                'tasa' => isset($n['tasa_anual']) ? FormatoDocumento::porcentaje((string) $n['tasa_anual']) : null,
                'frecuencia' => $n['frecuencia'] ?? null,
                'plazo' => isset($n['plazo']) ? (string) $n['plazo'] : null,
                'cuota' => isset($n['cuota']) ? FormatoDocumento::moneda((string) $n['cuota']) : null,
                'nuevo_principal' => FormatoDocumento::moneda($sim->nuevo_principal),
                'capitalizado' => FormatoDocumento::moneda($sim->monto_capitalizado),
                'remanente' => isset($n['remanente_exigible']) ? FormatoDocumento::moneda((string) $n['remanente_exigible']) : null,
                'dinero_nuevo' => isset($n['dinero_nuevo']) ? FormatoDocumento::moneda((string) $n['dinero_nuevo']) : null,
                'monto_condonacion' => isset($n['monto_condonacion']) ? FormatoDocumento::moneda((string) $n['monto_condonacion']) : null,
            ],
            'comparativo' => [
                'total_liquidacion' => FormatoDocumento::moneda($sim->total_liquidacion),
                'costo_anterior' => FormatoDocumento::moneda($sim->costo_restante_anterior),
                'costo_nuevo' => FormatoDocumento::moneda($sim->costo_total_nuevo),
                'diferencia' => FormatoDocumento::moneda($sim->diferencia->abs()),
                'diferencia_es_ahorro' => $sim->diferencia->isNegative(),
                'cat_anterior' => $sim->cat_anterior !== null ? FormatoDocumento::porcentaje($sim->cat_anterior) : 'N/D',
                'cat_nuevo' => $sim->cat_nuevo !== null ? FormatoDocumento::porcentaje($sim->cat_nuevo) : 'N/D',
            ],
            'tabla' => $tabla,
            'totales' => $tot === null ? null : array_map(fn ($v) => FormatoDocumento::numero((string) $v), $tot),
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return list<string>
     */
    public function clausulas(SolicitudReestructura $s, array $datos, string $empresa): array
    {
        $texto = PoliticaReestructura::vigente()->clausulas_convenio ?: PoliticaReestructura::CLAUSULAS_POR_OMISION;
        $valores = [
            'cliente' => $datos['solicitud']['cliente'],
            'empresa' => $empresa,
            'numero_contrato' => implode(', ', array_column($datos['anteriores'], 'numero_contrato')),
            'fecha' => $datos['solicitud']['fecha_efectiva'],
            'nuevo_principal' => $datos['nuevas']['nuevo_principal'],
            'plazo' => $datos['nuevas']['plazo'] ?? '',
            'frecuencia' => $datos['nuevas']['frecuencia'] ?? '',
            'tasa' => $datos['nuevas']['tasa'] ?? '',
            'cat' => $datos['comparativo']['cat_nuevo'],
            'folio' => $s->folio,
        ];

        return self::sustituir($texto, $valores);
    }

    /**
     * Sustitución segura: solo marcadores de la lista blanca; los desconocidos se eliminan.
     * El resultado es texto plano (la vista lo escapa con {{ }}).
     *
     * @param  array<string, string>  $valores
     * @return list<string>
     */
    public static function sustituir(string $texto, array $valores): array
    {
        $r = preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn (array $m) => in_array($m[1], self::MARCADORES, true) ? (string) ($valores[$m[1]] ?? '') : '', $texto) ?? '';

        return array_values(array_filter(array_map('trim', preg_split('/\R/', $r) ?: []), fn (string $l) => $l !== ''));
    }
}
