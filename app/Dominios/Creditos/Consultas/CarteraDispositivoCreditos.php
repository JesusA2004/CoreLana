<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consultas;

use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Datos\CobroDelDiaDispositivo;
use App\Dominios\Sincronizacion\Datos\ElementoCarteraDispositivo;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Cartera del gestor para el paquete offline (contrato FuenteCarteraDispositivo de Sincronización).
 *
 * Créditos vigentes/vencidos de la empresa en contexto que el usuario opera HOY:
 *  - asignados a él en asignaciones_cartera (titular o volante temporal) y vigentes en el instante, o
 *  - de las rutas que opera hoy según Rutas (propias no suspendidas + coberturas de volante autorizadas:
 *    ResolutorCoberturaRuta::rutasQueOperaHoy).
 * PII mínima: nombre corto (nombre de pila + inicial), sin CURP/RFC/domicilio/teléfono completo. Los saldos
 * vienen de la proyección (saldos_credito / conceptos_cuota de cuotas vigentes) y son dato de corte para el
 * ticket provisional; nunca autoridad de cálculo. La referencia de pago es la vigente (no se genera aquí).
 */
final class CarteraDispositivoCreditos implements FuenteCarteraDispositivo
{
    public const LOTE = 500;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ResolutorCoberturaRuta $coberturas,
    ) {}

    public function cartera(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        $hoy = $this->hoy($instante);
        $corte = $instante->toIso8601String();
        $ultimo = 0;
        do {
            $filas = $this->consultaCreditos($gestor, $instante)
                ->join('personas as p', 'p.id', '=', 'c.persona_id')
                ->join('clientes as cl', 'cl.id', '=', 'c.cliente_id')
                ->join('sucursales as s', 's.id', '=', 'c.sucursal_id')
                ->join('productos_crediticios as pr', 'pr.id', '=', 'c.producto_crediticio_id')
                ->leftJoin('personas_fisicas as pf', 'pf.persona_id', '=', 'c.persona_id')
                ->leftJoin('saldos_credito as sc', 'sc.credito_id', '=', 'c.id')
                ->leftJoin('versiones_condiciones_credito as v', 'v.id', '=', 'c.version_condiciones_vigente_id')
                ->leftJoin('rutas as r', 'r.id', '=', 'c.ruta_id')
                ->leftJoin('grupos_solidarios as g', 'g.id', '=', 'c.grupo_id')
                ->leftJoin('referencias_pago as rp', function ($j) {
                    $j->on('rp.referenciable_id', '=', 'c.id')->where('rp.referenciable_tipo', 'credito')->where('rp.vigente', true);
                })
                ->where('c.id', '>', $ultimo)
                ->orderBy('c.id')->limit(self::LOTE)
                ->get([
                    'c.id', 'c.uuid', 'c.numero_contrato', 'c.estado', 'cl.uuid as cliente_uuid', 's.uuid as sucursal_uuid', 'r.uuid as ruta_uuid',
                    'g.uuid as grupo_uuid', 'pr.nombre as producto_nombre', 'p.nombre_completo', 'pf.nombres', 'pf.primer_apellido',
                    'sc.saldo_total', 'sc.fecha_siguiente_pago', 'v.cuota_total', 'v.cuota', 'rp.referencia',
                ]);
            if ($filas->isEmpty()) {
                break;
            }
            $ultimo = (int) $filas->last()->id;
            $ids = array_values(array_map(fn ($f) => (int) $f->id, $filas->all()));
            $cuotas = $this->cuotasConSaldo($ids);

            $porConcepto = [];
            foreach (DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')->whereIn('cc.credito_id', $ids)
                ->where('cu.vigente', true)->groupBy('cc.credito_id', 'cc.categoria')->havingRaw('SUM(cc.saldo) <> 0')
                ->selectRaw('cc.credito_id, cc.categoria, SUM(cc.saldo) AS saldo')->orderBy('cc.categoria')->get() as $f) {
                $porConcepto[(int) $f->credito_id][(string) $f->categoria] = Decimal::texto((string) $f->saldo);
            }

            foreach ($filas as $f) {
                $id = (int) $f->id;
                $exigible = Decimal::cero();
                $diasAtraso = 0;
                $proxima = null;
                foreach ($cuotas[$id] ?? [] as $cu) {
                    $venc = CarbonImmutable::parse((string) $cu->fecha_vencimiento)->startOfDay();
                    if ($venc->lessThanOrEqualTo($hoy)) {
                        $exigible = $exigible->plus((string) $cu->saldo);
                        if ($venc->lessThan($hoy)) {
                            $diasAtraso = max($diasAtraso, (int) $venc->diffInDays($hoy));
                        }
                    } else {
                        $proxima ??= $cu;
                    }
                }
                $nombre = $f->nombres !== null
                    ? ElementoCarteraDispositivo::nombreCorto((string) $f->nombres, $f->primer_apellido !== null ? (string) $f->primer_apellido : null)
                    : mb_substr((string) $f->nombre_completo, 0, 60);
                $cuotaMonto = $proxima !== null ? (string) $proxima->saldo : (string) ($f->cuota_total ?? $f->cuota ?? '0');
                $saldoTotal = BigDecimal::of((string) ($f->saldo_total ?? '0'));

                yield new ElementoCarteraDispositivo(
                    creditoUuid: (string) $f->uuid,
                    numeroContrato: (string) $f->numero_contrato,
                    clienteUuid: (string) $f->cliente_uuid,
                    nombreCorto: $nombre,
                    sucursalUuid: (string) $f->sucursal_uuid,
                    estadoCredito: (string) $f->estado,
                    saldoTotal: Decimal::texto($saldoTotal),
                    saldoExigible: Decimal::texto($exigible),
                    cuotaMonto: Decimal::texto($cuotaMonto),
                    proximaFechaPago: $proxima !== null ? (string) $proxima->fecha_vencimiento : ($f->fecha_siguiente_pago !== null ? (string) $f->fecha_siguiente_pago : null),
                    diasAtraso: $diasAtraso,
                    datoCorteEn: $corte,
                    rutaUuid: $f->ruta_uuid !== null ? (string) $f->ruta_uuid : null,
                    productoNombre: (string) $f->producto_nombre,
                    referenciaPago: $f->referencia !== null ? (string) $f->referencia : null,
                    grupoUuid: $f->grupo_uuid !== null ? (string) $f->grupo_uuid : null,
                    saldosPorConcepto: $porConcepto[$id] ?? [],
                );
            }
        } while ($filas->count() === self::LOTE);
    }

    public function cobrosDelDia(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        $hoy = $this->hoy($instante);
        $corte = $instante->toIso8601String();
        $ultimo = 0;
        do {
            $filas = $this->consultaCreditos($gestor, $instante)->where('c.id', '>', $ultimo)->orderBy('c.id')->limit(self::LOTE)->get(['c.id', 'c.uuid']);
            if ($filas->isEmpty()) {
                break;
            }
            $ultimo = (int) $filas->last()->id;
            $cuotas = $this->cuotasConSaldo(array_values(array_map(fn ($f) => (int) $f->id, $filas->all())), $hoy);
            foreach ($filas as $f) {
                foreach ($cuotas[(int) $f->id] ?? [] as $cu) {
                    $venc = CarbonImmutable::parse((string) $cu->fecha_vencimiento)->startOfDay();
                    $hoyVence = $venc->equalTo($hoy);
                    yield new CobroDelDiaDispositivo(
                        creditoUuid: (string) $f->uuid,
                        numeroCuota: (int) $cu->numero,
                        fechaVencimiento: $venc->toDateString(),
                        montoExigible: $hoyVence ? (string) $cu->saldo : '0',
                        montoAtrasado: $hoyVence ? '0' : (string) $cu->saldo,
                        datoCorteEn: $corte,
                        cuotaUuid: (string) $cu->uuid,
                    );
                }
            }
        } while ($filas->count() === self::LOTE);
    }

    /** Créditos activos de la empresa en contexto que el gestor opera en el instante. */
    private function consultaCreditos(User $gestor, CarbonImmutable $instante): Builder
    {
        $empresaId = $this->contexto->idRequerido();
        $rutas = array_map(fn (array $r) => (int) $r['ruta']->id, $this->coberturas->rutasQueOperaHoy($gestor, $instante));
        $momento = $instante->toIso8601String();

        return DB::table('creditos as c')
            ->where('c.empresa_id', $empresaId)
            ->whereIn('c.estado', ['vigente', 'vencido'])
            ->where(function (Builder $q) use ($gestor, $rutas, $momento) {
                $q->whereExists(fn (Builder $a) => $a->from('asignaciones_cartera as ac')->whereColumn('ac.credito_id', 'c.id')
                    ->where('ac.usuario_id', $gestor->id)
                    ->whereIn('ac.rol', [RolAsignacionCartera::Titular->value, RolAsignacionCartera::VolanteTemporal->value])
                    ->where('ac.vigente_desde', '<=', $momento)
                    ->where(fn (Builder $v) => $v->whereNull('ac.vigente_hasta')->orWhere('ac.vigente_hasta', '>', $momento)));
                if ($rutas !== []) {
                    $q->orWhereIn('c.ruta_id', $rutas);
                }
            });
    }

    /**
     * Cuotas vigentes con saldo > 0 por crédito (opcionalmente solo las que vencen a más tardar $hasta).
     *
     * @param  list<int>  $ids
     * @return array<int, list<stdClass>>
     */
    private function cuotasConSaldo(array $ids, ?CarbonImmutable $hasta = null): array
    {
        $r = [];
        $q = DB::table('cuotas as cu')->join('conceptos_cuota as cc', 'cc.cuota_id', '=', 'cu.id')
            ->whereIn('cu.credito_id', $ids)->where('cu.vigente', true)
            ->groupBy('cu.id', 'cu.uuid', 'cu.credito_id', 'cu.numero', 'cu.fecha_vencimiento')->havingRaw('SUM(cc.saldo) > 0')
            ->orderBy('cu.credito_id')->orderBy('cu.numero')
            ->select(['cu.id', 'cu.uuid', 'cu.credito_id', 'cu.numero', 'cu.fecha_vencimiento', DB::raw('SUM(cc.saldo) AS saldo')]);
        if ($hasta !== null) {
            $q->where('cu.fecha_vencimiento', '<=', $hasta->toDateString());
        }
        foreach ($q->get() as $cu) {
            $r[(int) $cu->credito_id][] = $cu;
        }

        return $r;
    }

    /** Fecha de negocio del instante en la zona horaria de la empresa. */
    private function hoy(CarbonImmutable $instante): CarbonImmutable
    {
        $zona = (string) (DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('zona_horaria') ?: config('app.timezone'));

        return CarbonImmutable::parse($instante->setTimezone($zona)->toDateString())->startOfDay();
    }
}
