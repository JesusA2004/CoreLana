<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consultas;

use App\Dominios\Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\CuotaParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cuotas vigentes con saldo > 0 para recordatorios (cursor perezoso, empresa en contexto).
 * Temporales (OR): vencimiento = F + n (días antes), vencimiento = F − n (días después),
 * dias_atraso del crédito en [min, max].
 */
final class CuotasParaRecordatorioCreditos implements ConsultaCuotasParaRecordatorio
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public function cuotas(FiltroAudienciaRecordatorio $filtro, CarbonImmutable $fechaReferencia): iterable
    {
        $f = $fechaReferencia->startOfDay();
        $q = DB::table('cuotas as cu')
            ->join('creditos as c', 'c.id', '=', 'cu.credito_id')
            ->join('personas as p', 'p.id', '=', 'c.persona_id')
            ->join('clientes as cl', 'cl.id', '=', 'c.cliente_id')
            ->join('sucursales as s', 's.id', '=', 'c.sucursal_id')
            ->join('productos_crediticios as pr', 'pr.id', '=', 'c.producto_crediticio_id')
            ->leftJoin('grupos_solidarios as g', 'g.id', '=', 'c.grupo_id')
            ->leftJoin('saldos_credito as sc', 'sc.credito_id', '=', 'c.id')
            ->leftJoin('referencias_pago as rp', function ($j) {
                $j->on('rp.referenciable_id', '=', 'c.id')->where('rp.referenciable_tipo', 'credito')->where('rp.vigente', true);
            })
            ->where('cu.empresa_id', $this->contexto->idRequerido())
            ->where('cu.vigente', true)
            ->whereRaw('(SELECT COALESCE(SUM(cc.saldo), 0) FROM conceptos_cuota cc WHERE cc.cuota_id = cu.id) > 0')
            ->whereIn('c.estado', $filtro->estadosCredito !== [] ? $filtro->estadosCredito : ['vigente', 'vencido']);

        if ($filtro->sucursales !== []) {
            $q->whereIn('s.uuid', $filtro->sucursales);
        }
        if ($filtro->productos !== []) {
            $q->whereIn('pr.uuid', $filtro->productos);
        }
        if ($filtro->grupos !== []) {
            $q->whereIn('g.uuid', $filtro->grupos);
        }
        if ($filtro->segmentos !== []) {
            $q->whereIn('cl.segmento', $filtro->segmentos);
        }
        $q->where(function ($w) use ($filtro, $f) {
            $alguno = false;
            if ($filtro->diasAntesVencimiento !== []) {
                $w->orWhereIn('cu.fecha_vencimiento', array_map(fn (int $n) => $f->addDays($n)->toDateString(), $filtro->diasAntesVencimiento));
                $alguno = true;
            }
            if ($filtro->diasDespuesVencimiento !== []) {
                $w->orWhereIn('cu.fecha_vencimiento', array_map(fn (int $n) => $f->subDays($n)->toDateString(), $filtro->diasDespuesVencimiento));
                $alguno = true;
            }
            if ($filtro->atrasoMinimo !== null || $filtro->atrasoMaximo !== null) {
                $w->orWhere(function ($r) use ($filtro, $f) {
                    $r->where('cu.fecha_vencimiento', '<', $f->toDateString())
                        ->where('sc.dias_atraso', '>=', $filtro->atrasoMinimo ?? 1)
                        ->when($filtro->atrasoMaximo !== null, fn ($x) => $x->where('sc.dias_atraso', '<=', $filtro->atrasoMaximo));
                });
                $alguno = true;
            }
            if (! $alguno) {
                $w->whereRaw('false');
            }
        });

        $q->orderBy('cu.id')->select([
            'cu.id', 'cu.uuid as cuota_uuid', 'cu.numero', 'cu.fecha_vencimiento', 'c.uuid as credito_uuid', 'c.numero_contrato', 'c.persona_id',
            'p.nombre_completo', 'c.estado', 's.uuid as sucursal_uuid', 'pr.uuid as producto_uuid', 'g.uuid as grupo_uuid', 'cl.segmento',
            'rp.referencia', 'sc.dias_atraso',
            DB::raw('(SELECT SUM(cc.saldo) FROM conceptos_cuota cc WHERE cc.cuota_id = cu.id) AS saldo'),
        ]);

        foreach ($q->lazyById(500, 'cu.id', 'id') as $r) {
            $venc = CarbonImmutable::parse((string) $r->fecha_vencimiento)->startOfDay();
            yield new CuotaParaRecordatorio(
                cuotaUuid: (string) $r->cuota_uuid,
                creditoUuid: (string) $r->credito_uuid,
                creditoFolio: (string) $r->numero_contrato,
                personaId: (int) $r->persona_id,
                clienteNombre: (string) $r->nombre_completo,
                monto: (string) BigDecimal::of((string) $r->saldo)->toScale(2),
                fechaVencimiento: $venc->toDateString(),
                diasAtraso: $venc->lessThan($f) ? (int) $venc->diffInDays($f) : 0,
                estadoCredito: (string) $r->estado,
                numeroCuota: (int) $r->numero,
                sucursalUuid: $r->sucursal_uuid !== null ? (string) $r->sucursal_uuid : null,
                productoUuid: $r->producto_uuid !== null ? (string) $r->producto_uuid : null,
                grupoUuid: $r->grupo_uuid !== null ? (string) $r->grupo_uuid : null,
                segmento: $r->segmento !== null ? (string) $r->segmento : null,
                referenciaPago: $r->referencia !== null ? (string) $r->referencia : null,
            );
        }
    }
}
