<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Datos\ElementoCola;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cola diaria de cobranza de un gestor ("cobros de hoy" priorizados). F = fecha de negocio de hoy.
 *
 * Entra un crédito de su cartera (CarteraGestor) si tiene algo que hacer HOY:
 *   saldo exigible vencido (cuotas con vencimiento < F) o que vence hoy (= F), o una promesa pendiente con
 *   fecha de compromiso ≤ F, o una siguiente acción programada (última gestión) ≤ F.
 *
 * dias_atraso = F − vencimiento de la cuota vigente impaga más antigua (= dias_vencido de Créditos).
 * monto_exigible = vencido + hoy (Σ saldo de conceptos de esas cuotas; incluye moratorio asentado).
 *
 * Puntaje (pesos decimales configurables, docs/cobranza.md §4):
 *   peso_dias_atraso × min(dias_atraso, tope_dias_atraso)
 * + peso_monto_exigible × monto_exigible / 100
 * + peso_promesa_hoy   si una promesa pendiente vence hoy
 * + peso_cuota_hoy     si una cuota vence hoy
 * + peso_sin_gestion   si no hay gestión en los últimos dias_sin_gestion días (incluye nunca)
 * + peso_siguiente_accion si la siguiente acción programada ya toca (≤ F)
 * redondeado a 2 decimales (HalfUp). Orden: puntaje desc, orden en la ruta (puntos_ruta de Rutas) asc
 * (sin parada al final), número de contrato asc.
 */
final class ColaCobranza
{
    public function __construct(
        private readonly CarteraGestor $cartera,
        private readonly ConfiguracionCobranza $config,
        private readonly FechaNegocio $fechas,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return list<ElementoCola>
     */
    public function para(User $gestor, ?CarbonImmutable $fecha = null, ?CarbonImmutable $instante = null): array
    {
        $f = $fecha ?? $this->fechas->hoy();
        $creditos = $this->cartera->creditosDe($gestor, $instante);
        if ($creditos === []) {
            return [];
        }
        $ids = array_keys($creditos);
        $fs = $f->toDateString();

        $exigibles = collect(DB::select(
            'SELECT cu.credito_id,
                    COALESCE(SUM(cc.saldo) FILTER (WHERE cu.fecha_vencimiento < ?::date), 0) AS vencido,
                    COALESCE(SUM(cc.saldo) FILTER (WHERE cu.fecha_vencimiento = ?::date), 0) AS hoy,
                    MIN(cu.fecha_vencimiento) FILTER (WHERE cu.fecha_vencimiento < ?::date AND cc.saldo > 0) AS primera_vencida
               FROM cuotas cu JOIN conceptos_cuota cc ON cc.cuota_id = cu.id
              WHERE cu.vigente AND cu.fecha_vencimiento <= ?::date AND cu.credito_id IN ('.implode(',', array_map('intval', $ids)).')
              GROUP BY cu.credito_id',
            [$fs, $fs, $fs, $fs]
        ))->keyBy('credito_id');

        $promesas = DB::table('promesas_pago')->whereIn('credito_id', $ids)->where('estado', 'pendiente')
            ->get(['credito_id', 'uuid', 'monto', 'fecha_compromiso'])->keyBy('credito_id');

        $gestiones = collect(DB::select(
            'SELECT DISTINCT ON (credito_id) credito_id, fecha_gestion, siguiente_accion, siguiente_accion_fecha
               FROM gestiones_cobranza WHERE credito_id IN ('.implode(',', array_map('intval', $ids)).')
              ORDER BY credito_id, fecha_gestion DESC, id DESC'
        ))->keyBy('credito_id');

        $info = DB::table('creditos as c')->join('personas as p', 'p.id', '=', 'c.persona_id')
            ->leftJoin('rutas as r', 'r.id', '=', 'c.ruta_id')
            ->whereIn('c.id', $ids)
            ->get(['c.id', 'c.uuid', 'c.numero_contrato', 'c.cliente_id', 'c.ruta_id', 'p.nombre_completo', 'r.uuid as ruta_uuid'])->keyBy('id');

        $orden = DB::table('puntos_ruta as pr')->join('creditos as c', function ($j): void {
            $j->on('c.ruta_id', '=', 'pr.ruta_id')->on('c.cliente_id', '=', 'pr.cliente_id');
        })->whereIn('c.id', $ids)->groupBy('c.id')->selectRaw('c.id, MIN(pr.orden) AS orden')->pluck('orden', 'c.id');

        $pesos = [
            'dias' => $this->config->decimal('cobranza.cola.peso_dias_atraso'),
            'monto' => $this->config->decimal('cobranza.cola.peso_monto_exigible'),
            'promesa' => $this->config->decimal('cobranza.cola.peso_promesa_hoy'),
            'cuota' => $this->config->decimal('cobranza.cola.peso_cuota_hoy'),
            'sin_gestion' => $this->config->decimal('cobranza.cola.peso_sin_gestion'),
            'accion' => $this->config->decimal('cobranza.cola.peso_siguiente_accion'),
        ];
        $tope = $this->config->entero('cobranza.cola.tope_dias_atraso');
        $limiteGestion = $f->subDays($this->config->entero('cobranza.cola.dias_sin_gestion'));
        $zona = (string) (DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('zona_horaria') ?? '');

        $elementos = [];
        foreach ($creditos as $id => $origen) {
            $c = $info[$id] ?? null;
            if ($c === null) {
                continue;
            }
            $e = $exigibles[$id] ?? null;
            $vencido = Decimal::monto((string) ($e->vencido ?? '0'));
            $hoy = Decimal::monto((string) ($e->hoy ?? '0'));
            $exigible = $vencido->plus($hoy);
            $dias = ($e->primera_vencida ?? null) !== null ? (int) FechaNegocio::de((string) $e->primera_vencida)->diffInDays($f) : 0;
            $p = $promesas[$id] ?? null;
            $promesaHoy = $p !== null && (string) $p->fecha_compromiso === $fs;
            $promesaToca = $p !== null && (string) $p->fecha_compromiso <= $fs;
            $g = $gestiones[$id] ?? null;
            $ultima = $g !== null ? CarbonImmutable::parse((string) $g->fecha_gestion) : null;
            $ultimaFecha = $ultima !== null ? FechaNegocio::de($ultima->setTimezone($zona !== '' ? $zona : 'UTC')->toDateString()) : null;
            $sinGestion = $ultimaFecha === null || $ultimaFecha->lessThanOrEqualTo($limiteGestion);
            $accionToca = $g !== null && $g->siguiente_accion_fecha !== null && (string) $g->siguiente_accion_fecha <= $fs;

            if (! $exigible->isPositive() && ! $promesaToca && ! $accionToca) {
                continue;
            }

            $motivos = [];
            $puntaje = BigDecimal::zero();
            if ($dias > 0) {
                $puntaje = $puntaje->plus($pesos['dias']->multipliedBy(min($dias, $tope)));
                $motivos[] = 'dias_atraso';
            }
            if ($exigible->isPositive()) {
                $puntaje = $puntaje->plus($pesos['monto']->multipliedBy(Decimal::dividir($exigible, 100)));
                $motivos[] = 'monto_exigible';
            }
            if ($promesaHoy) {
                $puntaje = $puntaje->plus($pesos['promesa']);
                $motivos[] = 'promesa_vence_hoy';
            }
            if ($hoy->isPositive()) {
                $puntaje = $puntaje->plus($pesos['cuota']);
                $motivos[] = 'cuota_vence_hoy';
            }
            if ($sinGestion) {
                $puntaje = $puntaje->plus($pesos['sin_gestion']);
                $motivos[] = 'sin_gestion_reciente';
            }
            if ($accionToca) {
                $puntaje = $puntaje->plus($pesos['accion']);
                $motivos[] = 'siguiente_accion';
            }

            $elementos[] = new ElementoCola(
                creditoId: (int) $id,
                creditoUuid: (string) $c->uuid,
                numeroContrato: (string) $c->numero_contrato,
                cliente: self::nombreCorto((string) $c->nombre_completo),
                rutaUuid: $c->ruta_uuid !== null ? (string) $c->ruta_uuid : null,
                origen: $origen,
                diasAtraso: $dias,
                montoVencido: (string) $vencido,
                montoHoy: (string) $hoy,
                montoExigible: (string) $exigible,
                promesa: $p !== null ? ['uuid' => (string) $p->uuid, 'monto' => Decimal::texto((string) $p->monto), 'fecha_compromiso' => (string) $p->fecha_compromiso] : null,
                ultimaGestionEn: $ultima?->toIso8601String(),
                siguienteAccion: $g !== null && $g->siguiente_accion !== null ? (string) $g->siguiente_accion : null,
                siguienteAccionFecha: $g !== null && $g->siguiente_accion_fecha !== null ? (string) $g->siguiente_accion_fecha : null,
                ordenRuta: isset($orden[$id]) ? (int) $orden[$id] : null,
                puntaje: (string) $puntaje->toScale(2, RoundingMode::HalfUp),
                motivos: $motivos,
            );
        }

        usort($elementos, function (ElementoCola $a, ElementoCola $b): int {
            $cmp = Decimal::de($b->puntaje)->compareTo(Decimal::de($a->puntaje));
            if ($cmp !== 0) {
                return $cmp;
            }
            $oa = $a->ordenRuta ?? PHP_INT_MAX;
            $ob = $b->ordenRuta ?? PHP_INT_MAX;

            return $oa <=> $ob ?: strcmp($a->numeroContrato, $b->numeroContrato);
        });

        return $elementos;
    }

    /** "Juan Pérez López" → "Juan P." (PII mínima para la app y la cola). */
    public static function nombreCorto(string $nombre): string
    {
        $partes = preg_split('/\s+/', trim($nombre)) ?: [];
        if ($partes === [] || $partes[0] === '') {
            return '';
        }

        return count($partes) > 1 ? $partes[0].' '.mb_substr($partes[1], 0, 1).'.' : $partes[0];
    }
}
