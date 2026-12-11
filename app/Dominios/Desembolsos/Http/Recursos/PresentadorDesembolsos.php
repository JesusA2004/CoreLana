<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Http\Recursos;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Desembolsos\Modelos\AutorizacionDesembolso;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\HistorialEstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\IntentoDesembolso;
use App\Dominios\Desembolsos\Modelos\LiquidacionDesembolso;
use App\Dominios\Desembolsos\Modelos\RecepcionDesembolsoCampo;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use Illuminate\Support\Facades\DB;

/**
 * Representación API (montos como cadena, solo uuid públicos, CLABE enmascarada salvo permiso).
 */
final class PresentadorDesembolsos
{
    /**
     * @return array<string, mixed>
     */
    public static function solicitud(SolicitudDesembolso $s, bool $detalle = false, bool $clabeCompleta = false): array
    {
        $credito = Credito::query()->whereKey($s->credito_id)->first(['uuid', 'numero_contrato', 'estado']);
        $base = [
            'uuid' => $s->uuid,
            'folio' => $s->folio,
            'estado' => $s->estado->value,
            'origen' => $s->origen,
            'origen_credito' => $s->origen_credito,
            'credito' => $credito !== null ? ['uuid' => $credito->uuid, 'numero_contrato' => $credito->numero_contrato, 'estado' => $credito->estado->value] : null,
            'moneda' => $s->moneda,
            'monto_credito' => (string) $s->monto_credito,
            'total_descuentos' => (string) $s->total_descuentos,
            'neto_a_entregar' => (string) $s->neto_a_entregar,
            'metodo' => $s->metodo->value,
            'beneficiario' => [
                'nombre' => $s->beneficiario_nombre,
                'clabe' => $clabeCompleta ? $s->beneficiario_clabe_cifrada : $s->clabeEnmascarada(),
                'banco_clave' => $s->beneficiario_banco_clave,
            ],
            'cuenta_bancaria_uuid' => $s->cuenta_bancaria_id !== null ? DB::table('cuentas_bancarias')->where('id', $s->cuenta_bancaria_id)->value('uuid') : null,
            'referencia' => $s->referencia,
            'fecha_programada' => $s->fecha_programada->toDateString(),
            'aprobaciones_requeridas' => $s->aprobaciones_requeridas,
            'ronda_autorizacion' => $s->ronda_autorizacion,
            'autorizada_en' => $s->autorizada_en?->toIso8601String(),
            'observaciones' => $s->observaciones,
            'creada_en' => $s->created_at?->toIso8601String(),
        ];
        if (! $detalle) {
            return $base;
        }

        return $base + [
            'descuentos' => DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('id')->get()->map(fn (DescuentoDesembolso $d) => [
                'uuid' => $d->uuid, 'tipo' => $d->tipo->value, 'codigo' => $d->codigo, 'descripcion' => $d->descripcion,
                'monto' => (string) $d->monto, 'iva' => (string) $d->iva, 'total' => (string) $d->total,
                'categoria_lendus' => $d->categoria_lendus, 'cuenta_contable' => $d->cuenta_contable, 'origen' => $d->origen,
                'credito_liquidado_uuid' => $d->credito_liquidado_id !== null ? Credito::query()->whereKey($d->credito_liquidado_id)->value('uuid') : null,
                'fecha_cotizacion' => $d->fecha_cotizacion?->toDateString(),
            ])->all(),
            'autorizaciones' => AutorizacionDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('id')->get()->map(fn (AutorizacionDesembolso $a) => [
                'ronda' => $a->ronda, 'nivel' => $a->nivel, 'usuario' => DB::table('users')->where('id', $a->usuario_id)->value('name'),
                'monto' => (string) $a->monto, 'comentario' => $a->comentario, 'en' => $a->created_at->toIso8601String(),
            ])->all(),
            'historial' => HistorialEstadoSolicitudDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('id')->get()->map(fn (HistorialEstadoSolicitudDesembolso $h) => [
                'evento' => $h->evento, 'estado_anterior' => $h->estado_anterior, 'estado_nuevo' => $h->estado_nuevo, 'motivo' => $h->motivo,
                'usuario' => $h->usuario_id !== null ? DB::table('users')->where('id', $h->usuario_id)->value('name') : null, 'en' => $h->created_at->toIso8601String(),
            ])->all(),
            'intentos' => IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('numero')->get()->map(fn (IntentoDesembolso $i) => self::intento($i))->all(),
            'desembolso' => ($d = Desembolso::query()->where('solicitud_desembolso_id', $s->id)->first()) !== null ? self::desembolso($d) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function intento(IntentoDesembolso $i): array
    {
        return [
            'uuid' => $i->uuid, 'numero' => $i->numero, 'canal' => $i->canal, 'proveedor' => $i->proveedor, 'referencia_envio' => $i->referencia_envio,
            'monto' => (string) $i->monto, 'estado' => $i->estado->value, 'clave_rastreo' => $i->clave_rastreo, 'motivo_rechazo' => $i->motivo_rechazo,
            'enviado_en' => $i->enviado_en->toIso8601String(), 'resuelto_en' => $i->resuelto_en?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function desembolso(Desembolso $d): array
    {
        return [
            'uuid' => $d->uuid,
            'folio' => $d->folio,
            'metodo' => $d->metodo->value,
            'canal' => $d->canal,
            'monto_credito' => (string) $d->monto_credito,
            'descuentos' => [
                'apertura' => (string) $d->descuento_apertura, 'seguro' => (string) $d->descuento_seguro,
                'subproductos' => (string) $d->descuento_subproductos, 'refinanciamiento' => (string) $d->descuento_refinanciamiento,
                'garantia_liquida' => (string) $d->descuento_garantia_liquida, 'otros' => (string) $d->descuento_otros,
            ],
            'total_descuentos' => (string) $d->total_descuentos,
            'monto_neto_entregado' => (string) $d->monto_neto_entregado,
            'fecha_valor' => $d->fecha_valor->toDateString(),
            'dispersado_en' => $d->dispersado_en->toIso8601String(),
            'registrado_en' => $d->registrado_en->toIso8601String(),
            'referencia_bancaria' => $d->referencia_bancaria,
            'clave_rastreo' => $d->clave_rastreo,
            'movimiento_caja_uuid' => $d->movimiento_caja_uuid,
            'poliza_uuid' => $d->poliza_uuid,
            'contabilizacion' => $d->contabilizacion,
            'liquidaciones' => LiquidacionDesembolso::query()->where('desembolso_id', $d->id)->orderBy('id')->get()->map(fn (LiquidacionDesembolso $l) => [
                'uuid' => $l->uuid, 'credito_anterior_uuid' => Credito::query()->whereKey($l->credito_anterior_id)->value('uuid'),
                'tipo_relacion' => $l->tipo_relacion, 'monto' => (string) $l->monto, 'liquidado' => $l->liquidado, 'estado_credito_anterior' => $l->estado_credito_anterior,
            ])->all(),
            'conciliado' => DB::table('conciliaciones_desembolso')->where('desembolso_id', $d->id)->where('activa', true)->exists(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function recepcion(RecepcionDesembolsoCampo $r): array
    {
        return [
            'uuid' => $r->uuid, 'uuid_operacion' => $r->uuid_operacion, 'solicitud_desembolso_uuid' => $r->solicitud_desembolso_uuid,
            'fecha_entrega' => $r->fecha_entrega->toDateString(), 'monto_entregado' => (string) $r->monto_entregado,
            'estado' => $r->estado->value, 'observaciones' => $r->observaciones, 'intentos' => $r->intentos,
            'desembolso_uuid' => $r->desembolso_id !== null ? Desembolso::query()->whereKey($r->desembolso_id)->value('uuid') : null,
        ];
    }
}
