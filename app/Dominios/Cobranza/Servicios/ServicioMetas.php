<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\AlcanceMeta;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Periodos de cobranza: al ABRIR se fotografía la meta; al CERRAR se fotografía la efectividad (inmutables).
 *
 * Meta por cuota = sano por cobrar al inicio del periodo de las cuotas vigentes con vencimiento en
 * [desde, hasta] de créditos que no estén cancelados ni pendientes de desembolso:
 *   max(0, Σ saldo actual + Σ pagos aplicados con fecha_valor ≥ desde)   (capital + interés + IVA del interés)
 * Es decir, el saldo reconstruido al inicio (si se abre tarde no se pierde lo ya cobrado en el periodo).
 * Gestor = titular vigente al inicio de `desde` (asignaciones_cartera), si no el titular actual; ruta = la de
 * esa asignación o la del crédito; sucursal = la del crédito.
 */
final class ServicioMetas
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ConfiguracionCobranza $config,
        private readonly CalculadoraEfectividad $calculadora,
    ) {}

    public function abrir(User $usuario, string $clave, string $nombre, string $desde, string $hasta, ?int $periodoReporteId = null): PeriodoCobranza
    {
        $d = FechaNegocio::de($desde);
        $h = FechaNegocio::de($hasta);
        if ($h->lessThan($d)) {
            throw new ErrorCobranza('rango_invalido', 'El fin del periodo no puede ser anterior al inicio.', ['hasta' => ['Debe ser igual o posterior a desde.']]);
        }
        $empresaId = $this->contexto->idRequerido();

        return DB::transaction(function () use ($usuario, $clave, $nombre, $d, $h, $periodoReporteId, $empresaId): PeriodoCobranza {
            DB::statement('SELECT pg_advisory_xact_lock(?, ?)', [hexdec(substr(md5('cobranza.periodos'), 0, 7)), $empresaId]);
            $traslape = PeriodoCobranza::query()->where('desde', '<=', $h->toDateString())->where('hasta', '>=', $d->toDateString())->first();
            if ($traslape !== null) {
                throw new ErrorCobranza('periodo_traslapado', "El rango se traslapa con el periodo {$traslape->clave}.", null, 409);
            }
            if (PeriodoCobranza::query()->where('clave', $clave)->exists()) {
                throw new ErrorCobranza('periodo_duplicado', "Ya existe el periodo {$clave}.", null, 409);
            }

            $p = new PeriodoCobranza;
            $p->forceFill([
                'clave' => $clave, 'nombre' => $nombre, 'desde' => $d->toDateString(), 'hasta' => $h->toDateString(),
                'periodo_reporte_id' => $periodoReporteId,
                'dias_tolerancia_sano' => $this->config->entero('cobranza.efectividad.dias_tolerancia_sano'),
                'estado' => 'abierto', 'generado_por' => $usuario->id, 'generado_en' => Carbon::now(),
            ])->save();

            $zona = (string) (DB::table('empresas')->where('id', $empresaId)->value('zona_horaria') ?: config('app.timezone'));
            $inicio = CarbonImmutable::parse($d->toDateString(), $zona)->startOfDay();
            $cats = "'".implode("','", CalculadoraEfectividad::CATEGORIAS)."'";

            DB::insert("
                INSERT INTO metas_cobranza_detalle (empresa_id, periodo_id, credito_id, cuota_id, numero_cuota, fecha_vencimiento, gestor_id, ruta_id, sucursal_id, monto_meta, created_at)
                SELECT :e1, :periodo, c.id, cu.id, cu.numero, cu.fecha_vencimiento,
                       COALESCE(ai.usuario_id, aa.usuario_id), COALESCE(ai.ruta_id, aa.ruta_id, c.ruta_id), c.sucursal_id,
                       GREATEST(0,
                           COALESCE((SELECT SUM(cc.saldo) FROM conceptos_cuota cc WHERE cc.cuota_id = cu.id AND cc.categoria IN ({$cats})), 0)
                         + COALESCE((SELECT SUM(dm.monto) FROM detalles_movimiento_credito dm JOIN movimientos_credito mm ON mm.id = dm.movimiento_id
                                      WHERE dm.cuota_id = cu.id AND dm.efecto = 'pago' AND dm.categoria IN ({$cats}) AND mm.fecha_valor >= :desde1), 0)
                       ),
                       now()
                  FROM cuotas cu
                  JOIN creditos c ON c.id = cu.credito_id
                  LEFT JOIN LATERAL (SELECT a.usuario_id, a.ruta_id FROM asignaciones_cartera a
                                      WHERE a.credito_id = c.id AND a.rol = :rol1 AND a.vigente_desde <= :inicio1
                                        AND (a.vigente_hasta IS NULL OR a.vigente_hasta > :inicio2)
                                      ORDER BY a.vigente_desde DESC LIMIT 1) ai ON true
                  LEFT JOIN LATERAL (SELECT a.usuario_id, a.ruta_id FROM asignaciones_cartera a
                                      WHERE a.credito_id = c.id AND a.rol = :rol2 AND a.vigente_hasta IS NULL
                                      ORDER BY a.vigente_desde DESC LIMIT 1) aa ON true
                 WHERE c.empresa_id = :e2 AND cu.vigente AND cu.fecha_vencimiento BETWEEN :desde2 AND :hasta
                   AND c.estado NOT IN (:cancelado, :pendiente)
            ", [
                'e1' => $empresaId, 'e2' => $empresaId, 'periodo' => $p->id,
                'desde1' => $d->toDateString(), 'desde2' => $d->toDateString(), 'hasta' => $h->toDateString(),
                'rol1' => RolAsignacionCartera::Titular->value, 'rol2' => RolAsignacionCartera::Titular->value,
                'inicio1' => $inicio->toIso8601String(), 'inicio2' => $inicio->toIso8601String(),
                'cancelado' => EstadoCredito::Cancelado->value, 'pendiente' => EstadoCredito::PendienteDesembolso->value,
            ]);

            foreach ([AlcanceMeta::Gestor->value => 'gestor_id', AlcanceMeta::Ruta->value => 'ruta_id', AlcanceMeta::Sucursal->value => 'sucursal_id'] as $tipo => $col) {
                DB::insert("
                    INSERT INTO metas_cobranza (empresa_id, periodo_id, alcance_tipo, alcance_id, monto_meta, contratos, cuotas, created_at)
                    SELECT :e, :periodo, :tipo, {$col}, SUM(monto_meta), COUNT(DISTINCT credito_id), COUNT(*), now()
                      FROM metas_cobranza_detalle WHERE empresa_id = :e2 AND periodo_id = :periodo2 AND {$col} IS NOT NULL
                     GROUP BY {$col}", ['e' => $empresaId, 'e2' => $empresaId, 'periodo' => $p->id, 'periodo2' => $p->id, 'tipo' => $tipo]);
            }

            $total = (string) (DB::table('metas_cobranza')->where('empresa_id', $empresaId)->where('periodo_id', $p->id)->where('alcance_tipo', 'sucursal')->sum('monto_meta'));
            $this->auditoria->registrar('cobranza.periodo.abierto', $p, null, ['desde' => $p->desde->toDateString(), 'hasta' => $p->hasta->toDateString(), 'meta_total' => $total]);
            $this->outbox->registrar('cobranza.periodo_abierto', 'periodo_cobranza', $p->id, [
                'version' => 1, 'periodo_uuid' => $p->uuid, 'clave' => $p->clave, 'desde' => $p->desde->toDateString(), 'hasta' => $p->hasta->toDateString(), 'meta_total' => $total,
            ]);

            return $p;
        });
    }

    /** Cierra el periodo y fotografía la efectividad (inmutable). */
    public function cerrar(PeriodoCobranza $periodo, User $usuario): PeriodoCobranza
    {
        return DB::transaction(function () use ($periodo, $usuario): PeriodoCobranza {
            /** @var PeriodoCobranza $p */
            $p = PeriodoCobranza::query()->whereKey($periodo->id)->lockForUpdate()->firstOrFail();
            if ($p->cerrado()) {
                throw ErrorCobranza::estadoInvalido('El periodo', 'cerrado', 'cierre');
            }
            $ahora = Carbon::now();
            $filas = $this->calculadora->calcular($p);
            foreach ($filas as $f) {
                DB::table('resultados_efectividad')->insert($f + ['empresa_id' => $p->empresa_id, 'periodo_id' => $p->id, 'calculado_en' => $ahora]);
            }
            $p->forceFill(['estado' => 'cerrado', 'cerrado_por' => $usuario->id, 'cerrado_en' => $ahora])->save();
            $this->auditoria->registrar('cobranza.periodo.cerrado', $p, ['estado' => 'abierto'], ['estado' => 'cerrado', 'renglones' => count($filas)]);
            $this->outbox->registrar('cobranza.periodo_cerrado', 'periodo_cobranza', $p->id, ['version' => 1, 'periodo_uuid' => $p->uuid, 'clave' => $p->clave]);

            return $p;
        });
    }

    /**
     * Efectividad: si el periodo está cerrado se lee la foto; si está abierto se calcula en vivo.
     *
     * @return list<array<string, mixed>>
     */
    public function efectividad(PeriodoCobranza $periodo, ?AlcanceMeta $alcance = null): array
    {
        if (! $periodo->cerrado()) {
            return $this->calculadora->calcular($periodo, $alcance);
        }

        return array_values(DB::table('resultados_efectividad')->where('empresa_id', $periodo->empresa_id)->where('periodo_id', $periodo->id)
            ->when($alcance !== null, fn ($q) => $q->where('alcance_tipo', $alcance?->value))
            ->orderBy('alcance_tipo')->orderBy('alcance_id')->get()
            ->map(fn ($r) => [
                'alcance_tipo' => (string) $r->alcance_tipo, 'alcance_id' => (int) $r->alcance_id,
                'monto_meta' => (string) $r->monto_meta, 'cobrado_sano' => (string) $r->cobrado_sano,
                'cobrado_atraso' => (string) $r->cobrado_atraso, 'cobrado_vencido' => (string) $r->cobrado_vencido,
                'cobrado_total' => (string) $r->cobrado_total,
                'porcentaje_sano' => $r->porcentaje_sano !== null ? (string) $r->porcentaje_sano : null,
                'porcentaje_atraso' => $r->porcentaje_atraso !== null ? (string) $r->porcentaje_atraso : null,
                'porcentaje_vencido' => $r->porcentaje_vencido !== null ? (string) $r->porcentaje_vencido : null,
                'porcentaje_efectividad' => $r->porcentaje_efectividad !== null ? (string) $r->porcentaje_efectividad : null,
                'mora' => (string) $r->mora, 'contratos_meta' => (int) $r->contratos_meta, 'contratos_cobrados' => (int) $r->contratos_cobrados,
            ])->all());
    }

    /**
     * Sustituye ids internos por uuid y nombre para la API/reportes.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return list<array<string, mixed>>
     */
    public static function presentar(array $filas): array
    {
        $ids = ['gestor' => [], 'ruta' => [], 'sucursal' => []];
        foreach ($filas as $f) {
            $ids[$f['alcance_tipo']][] = $f['alcance_id'];
        }
        $mapas = [
            'gestor' => DB::table('users')->whereIn('id', $ids['gestor'])->get(['id', 'uuid', 'name as nombre'])->keyBy('id'),
            'ruta' => DB::table('rutas')->whereIn('id', $ids['ruta'])->get(['id', 'uuid', 'nombre'])->keyBy('id'),
            'sucursal' => DB::table('sucursales')->whereIn('id', $ids['sucursal'])->get(['id', 'uuid', 'nombre'])->keyBy('id'),
        ];

        return array_map(function (array $f) use ($mapas): array {
            $r = $mapas[$f['alcance_tipo']][$f['alcance_id']] ?? null;
            unset($f['alcance_id']);

            return ['alcance_uuid' => $r?->uuid, 'alcance_nombre' => $r?->nombre] + $f;
        }, $filas);
    }
}
