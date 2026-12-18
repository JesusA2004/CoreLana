<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Caja\Permisos as PermisosCaja;
use App\Dominios\Cobranza\Enums\AlcanceMeta;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Dominios\Cobranza\Permisos as PermisosCobranza;
use App\Dominios\Cobranza\Servicios\ServicioMetas;
use App\Dominios\Creditos\Permisos as PermisosCreditos;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Desembolsos\Permisos as PermisosDesembolsos;
use App\Dominios\Pagos\Permisos as PermisosPagos;
use App\Dominios\Revisiones\Servicios\VisibilidadBandeja;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores en vivo del tablero de inicio (docs/reportes.md, "Tablero"). Cada sección se incluye
 * solo si el usuario tiene el permiso de consulta de su dominio y se limita a las sucursales de su
 * ámbito para ese permiso. No hay fórmulas propias: se suman columnas que calcula el dominio dueño
 * (saldos_credito.tramo_mora / saldo_capital de Créditos, monto_credito de Desembolsos, montos de
 * Pagos) y la efectividad del periodo de cobranza la calcula ServicioMetas.
 *
 * Caché corta (TTL segundos) por empresa + ámbito (conjunto de sucursales por sección), nunca por
 * dato de otra empresa: la llave empieza por `empresas:{id}:tablero:`. La bandeja de revisiones es
 * por usuario (incluye casos asignados a él) y no se cachea.
 */
final class TableroIndicadores
{
    public const TTL = 60;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AlcanceReportes $alcances,
        private readonly FechaNegocio $fechas,
        private readonly ServicioMetas $metas,
        private readonly VisibilidadBandeja $bandeja,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function para(User $usuario): array
    {
        $empresaId = $this->contexto->idRequerido();
        $secciones = [
            'cartera' => $this->alcances->sucursalesOFalso($usuario, PermisosCreditos::CREDITO_VER, $empresaId),
            'colocacion' => $this->alcances->sucursalesOFalso($usuario, PermisosDesembolsos::DESEMBOLSO_VER, $empresaId),
            'cobranza' => $this->alcances->sucursalesOFalso($usuario, PermisosPagos::PAGO_VER, $empresaId),
            'metas' => $this->alcances->sucursalesOFalso($usuario, PermisosCobranza::EFECTIVIDAD_VER_EQUIPO, $empresaId),
            'cajas' => $this->alcances->sucursalesOFalso($usuario, PermisosCaja::CAJA_VER, $empresaId),
        ];
        $revisiones = $this->revisiones($usuario);
        if ($revisiones === null && array_filter($secciones, fn ($s) => $s !== false) === []) {
            throw new AuthorizationException('No tiene permiso para consultar indicadores del tablero.');
        }

        $hoy = $this->fechas->hoy();
        $periodo = PeriodoCobranza::query()->where('desde', '<=', $hoy->toDateString())->where('hasta', '>=', $hoy->toDateString())
            ->orderByDesc('desde')->first();
        $desde = $periodo !== null ? $periodo->desde : $hoy->startOfMonth();
        $hasta = $periodo !== null ? $periodo->hasta : $hoy->endOfMonth()->startOfDay();

        $llave = 'empresas:'.$empresaId.':tablero:'.hash('sha256', json_encode([$secciones, $hoy->toDateString(), $periodo?->id], JSON_THROW_ON_ERROR));
        /** @var array<string, mixed> $datos */
        $datos = Cache::remember($llave, self::TTL, fn () => array_filter([
            'cartera' => $secciones['cartera'] !== false ? $this->cartera($empresaId, $secciones['cartera']) : null,
            'colocacion' => $secciones['colocacion'] !== false ? $this->colocacion($empresaId, $secciones['colocacion'], $desde, $hasta) : null,
            'cobranza' => $secciones['cobranza'] !== false ? $this->cobranza($empresaId, $secciones['cobranza'], $hoy, $desde, $hasta, $periodo, $secciones['metas']) : null,
            'cajas' => $secciones['cajas'] !== false ? $this->cajas($empresaId, $secciones['cajas']) : null,
            'generado_en' => CarbonImmutable::now()->toIso8601String(),
        ], fn ($v) => $v !== null));

        return $datos + array_filter([
            'periodo' => ['uuid' => $periodo?->uuid, 'nombre' => $periodo?->nombre, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'fecha' => $hoy->toDateString()],
            'revisiones' => $revisiones,
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  list<int>|null  $sucursales
     * @return array<string, mixed>
     */
    private function cartera(int $empresaId, ?array $sucursales): array
    {
        $filas = DB::table('creditos as c')->join('saldos_credito as s', 's.credito_id', '=', 'c.id')
            ->where('c.empresa_id', $empresaId)->whereIn('c.estado', ['vigente', 'vencido'])
            ->when($sucursales !== null, fn ($q) => $q->whereIn('c.sucursal_id', $sucursales))
            ->groupBy('c.estado', 's.tramo_mora')
            ->selectRaw('c.estado, s.tramo_mora, COUNT(*) AS contratos, SUM(s.saldo_capital)::text AS capital, SUM(s.saldo_atrasado)::text AS atrasado')
            ->get();

        $cero = Decimal::monto('0');
        $vigente = $cero;
        $vencida = $cero;
        $contratos = 0;
        $tramos = [];
        foreach ($filas as $f) {
            $capital = Decimal::monto((string) $f->capital);
            $contratos += (int) $f->contratos;
            $f->estado === 'vencido' ? $vencida = $vencida->plus($capital) : $vigente = $vigente->plus($capital);
            $t = (string) $f->tramo_mora;
            $tramos[$t] ??= ['tramo' => $t, 'contratos' => 0, 'saldo_capital' => $cero, 'saldo_atrasado' => $cero];
            $tramos[$t]['contratos'] += (int) $f->contratos;
            $tramos[$t]['saldo_capital'] = $tramos[$t]['saldo_capital']->plus($capital);
            $tramos[$t]['saldo_atrasado'] = $tramos[$t]['saldo_atrasado']->plus(Decimal::monto((string) $f->atrasado));
        }
        $orden = ['0' => 0, '1-30' => 1, '31-60' => 2, '61-90' => 3, '91-120' => 4, '>120' => 5];
        uksort($tramos, fn ($a, $b) => ($orden[$a] ?? 9) <=> ($orden[$b] ?? 9));
        $total = $vigente->plus($vencida);

        return [
            'contratos' => $contratos,
            'saldo_vigente' => (string) $vigente,
            'saldo_vencido' => (string) $vencida,
            'saldo_total' => (string) $total,
            'indice_morosidad' => $total->isZero() ? null : (string) $vencida->dividedBy($total, 6, RoundingMode::HalfUp),
            'mora_por_tramo' => array_values(array_map(fn (array $t) => [
                'tramo' => $t['tramo'], 'contratos' => $t['contratos'],
                'saldo_capital' => (string) $t['saldo_capital'], 'saldo_atrasado' => (string) $t['saldo_atrasado'],
            ], $tramos)),
        ];
    }

    /**
     * @param  list<int>|null  $sucursales
     * @return array<string, mixed>
     */
    private function colocacion(int $empresaId, ?array $sucursales, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        // Colocación = créditos desembolsados en el periodo (fecha y monto que fija Créditos al activar).
        $f = DB::table('creditos')->where('empresa_id', $empresaId)->whereNotIn('estado', ['cancelado', 'pendiente_desembolso'])
            ->whereBetween('fecha_desembolso', [$desde->toDateString(), $hasta->toDateString()])
            ->when($sucursales !== null, fn ($q) => $q->whereIn('sucursal_id', $sucursales))
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(monto), 0)::text AS monto')
            ->first();

        return ['creditos' => (int) ($f->n ?? 0), 'monto' => (string) Decimal::monto((string) ($f->monto ?? '0'))];
    }

    /**
     * @param  list<int>|null  $sucursales
     * @param  list<int>|null|false  $sucursalesMetas
     * @return array<string, mixed>
     */
    private function cobranza(int $empresaId, ?array $sucursales, CarbonImmutable $hoy, CarbonImmutable $desde, CarbonImmutable $hasta, ?PeriodoCobranza $periodo, array|null|false $sucursalesMetas): array
    {
        $suma = fn (CarbonImmutable $de, CarbonImmutable $a) => DB::table('pagos')->where('empresa_id', $empresaId)
            ->whereBetween('fecha_valor', [$de->toDateString(), $a->toDateString()])->where('estado', '<>', 'reversado')
            ->when($sucursales !== null, fn ($q) => $q->whereIn('sucursal_id', $sucursales))
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(monto), 0)::text AS monto')->first();
        $dia = $suma($hoy, $hoy);
        $per = $suma($desde, $hasta);

        $meta = null;
        if ($periodo !== null && $sucursalesMetas !== false) {
            $filas = array_filter($this->metas->efectividad($periodo, AlcanceMeta::Sucursal),
                fn (array $r) => $sucursalesMetas === null || in_array((int) $r['alcance_id'], $sucursalesMetas, true));
            $montoMeta = Decimal::monto('0');
            $cobrado = Decimal::monto('0');
            foreach ($filas as $r) {
                $montoMeta = $montoMeta->plus(BigDecimal::of((string) $r['monto_meta']));
                $cobrado = $cobrado->plus(BigDecimal::of((string) $r['cobrado_total']));
            }
            $meta = [
                'monto_meta' => (string) $montoMeta->toScale(2, RoundingMode::HalfUp),
                'cobrado_contra_meta' => (string) $cobrado->toScale(2, RoundingMode::HalfUp),
                'avance' => $montoMeta->isZero() ? null : (string) $cobrado->dividedBy($montoMeta, 6, RoundingMode::HalfUp),
            ];
        }

        return [
            'dia' => ['pagos' => (int) ($dia->n ?? 0), 'monto' => (string) Decimal::monto((string) ($dia->monto ?? '0'))],
            'periodo' => ['pagos' => (int) ($per->n ?? 0), 'monto' => (string) Decimal::monto((string) ($per->monto ?? '0'))],
            'meta' => $meta,
        ];
    }

    /**
     * @param  list<int>|null  $sucursales
     * @return array<string, mixed>
     */
    private function cajas(int $empresaId, ?array $sucursales): array
    {
        $filas = DB::table('sesiones_caja as s')->join('cajas as c', 'c.id', '=', 's.caja_id')
            ->where('s.empresa_id', $empresaId)->whereIn('s.estado', ['abierta', 'en_corte', 'pendiente_entrega'])
            ->when($sucursales !== null, fn ($q) => $q->whereIn('c.sucursal_id', $sucursales))
            ->groupBy('s.estado', 's.es_continuidad')->selectRaw('s.estado, s.es_continuidad, COUNT(*) AS n')->get();
        $conteo = ['abiertas' => 0, 'en_corte' => 0, 'pendientes_entrega' => 0, 'continuidad' => 0];
        foreach ($filas as $f) {
            if ((bool) $f->es_continuidad) {
                $conteo['continuidad'] += (int) $f->n;

                continue;
            }
            $conteo[match ($f->estado) {
                'abierta' => 'abiertas', 'en_corte' => 'en_corte', default => 'pendientes_entrega'
            }] += (int) $f->n;
        }
        $entregas = DB::table('entregas_efectivo as e')->join('cajas as c', 'c.id', '=', 'e.caja_id')
            ->where('e.empresa_id', $empresaId)->where('e.estado', 'pendiente_recepcion')
            ->when($sucursales !== null, fn ($q) => $q->whereIn('c.sucursal_id', $sucursales))
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(e.monto), 0)::text AS monto')->first();

        return $conteo + [
            'entregas_pendientes' => (int) ($entregas->n ?? 0),
            'monto_entregas_pendientes' => (string) Decimal::monto((string) ($entregas->monto ?? '0')),
        ];
    }

    /** @return array{abiertos: int, vencidos: int}|null */
    private function revisiones(User $usuario): ?array
    {
        try {
            $consulta = $this->bandeja->consulta($usuario)->whereIn('estado', ['abierto', 'asignado']);
        } catch (AuthorizationException) {
            return null;
        }

        return [
            'abiertos' => (clone $consulta)->count(),
            'vencidos' => (clone $consulta)->where('vence_en', '<', CarbonImmutable::now())->count(),
        ];
    }
}
