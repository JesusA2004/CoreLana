<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Enums\EstadoCuentaBancaria;
use App\Dominios\Tesoreria\Enums\EstadoTraslado;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Posición de efectivo. El saldo NUNCA se guarda: saldo = saldo_apertura + Σ abonos − Σ cargos
 * de movimientos_bancarios con fecha_valor ≤ fecha (lectura del primario).
 */
final class ServicioPosicionEfectivo
{
    public function saldoCuenta(CuentaBancaria $cuenta, ?CarbonImmutable $alDia = null): BigDecimal
    {
        $suma = DB::table('movimientos_bancarios')
            ->where('empresa_id', $cuenta->empresa_id)
            ->where('cuenta_bancaria_id', $cuenta->id)
            ->when($alDia !== null, fn ($q) => $q->where('fecha_valor', '<=', $alDia?->toDateString()))
            ->selectRaw('coalesce(sum(abono - cargo), 0)::text AS neto')
            ->value('neto');

        return $cuenta->saldo_apertura->plus(BigDecimal::of((string) ($suma ?? '0')))->toScale(2);
    }

    /**
     * Saldo, comprometido (fondeos autorizados sin enviar), disponible y tránsito por cuenta activa.
     *
     * @return array{fecha: string, cuentas: list<array<string, mixed>>, totales: array<string, array<string, string>>}
     */
    public function posicion(?CarbonImmutable $alDia = null): array
    {
        $cuentas = CuentaBancaria::query()->with('banco')->where('estado', EstadoCuentaBancaria::Activa->value)->orderBy('alias')->get();
        $netos = DB::table('movimientos_bancarios')
            ->whereIn('cuenta_bancaria_id', $cuentas->modelKeys())
            ->when($alDia !== null, fn ($q) => $q->where('fecha_valor', '<=', $alDia?->toDateString()))
            ->groupBy('cuenta_bancaria_id')
            ->selectRaw('cuenta_bancaria_id, sum(abono - cargo)::text AS neto')
            ->pluck('neto', 'cuenta_bancaria_id');

        $comprometido = $this->sumaPorCuenta(Fondeo::query()->where('estado', EstadoTraslado::Autorizado->value), 'cuenta_bancaria_origen_id');
        $entrantesRemesa = $this->sumaPorCuenta(Remesa::query()->where('estado', EstadoTraslado::Enviado->value), 'destino_cuenta_bancaria_id');
        $entrantesFondeo = $this->sumaPorCuenta(Fondeo::query()->where('estado', EstadoTraslado::Enviado->value)->whereNotNull('destino_cuenta_bancaria_id'), 'destino_cuenta_bancaria_id');

        $filas = [];
        $totales = [];
        foreach ($cuentas as $cuenta) {
            $saldo = $cuenta->saldo_apertura->plus(BigDecimal::of((string) ($netos[$cuenta->id] ?? '0')));
            $comp = $comprometido[$cuenta->id] ?? BigDecimal::zero();
            $transito = ($entrantesRemesa[$cuenta->id] ?? BigDecimal::zero())->plus($entrantesFondeo[$cuenta->id] ?? BigDecimal::zero());
            $disponible = $saldo->minus($comp);

            $filas[] = [
                'cuenta_bancaria_uuid' => $cuenta->uuid,
                'alias' => $cuenta->alias,
                'banco' => $cuenta->banco->nombre,
                'moneda' => $cuenta->moneda,
                'tipo' => $cuenta->tipo->value,
                'saldo' => Decimal::texto($saldo),
                'comprometido' => Decimal::texto($comp),
                'disponible' => Decimal::texto($disponible),
                'en_transito_entrante' => Decimal::texto($transito),
            ];

            $t = $totales[$cuenta->moneda] ?? ['saldo' => BigDecimal::zero(), 'comprometido' => BigDecimal::zero(), 'disponible' => BigDecimal::zero(), 'en_transito_entrante' => BigDecimal::zero()];
            $totales[$cuenta->moneda] = [
                'saldo' => $t['saldo']->plus($saldo),
                'comprometido' => $t['comprometido']->plus($comp),
                'disponible' => $t['disponible']->plus($disponible),
                'en_transito_entrante' => $t['en_transito_entrante']->plus($transito),
            ];
        }

        return [
            'fecha' => ($alDia ?? CarbonImmutable::now())->toDateString(),
            'cuentas' => $filas,
            'totales' => array_map(fn (array $t) => array_map(fn (BigDecimal $v) => Decimal::texto($v), $t), $totales),
        ];
    }

    /**
     * Fondeos enviados aún no recibidos (efectivo en tránsito hacia sucursales/cajas/cuentas).
     *
     * @return array{total: string, fondeos: array<int, array<string, mixed>>, remesas_total: string, remesas: array<int, array<string, mixed>>}
     */
    public function enTransito(): array
    {
        $fondeos = Fondeo::query()->where('estado', EstadoTraslado::Enviado->value)->orderBy('enviado_en')->get();
        $remesas = Remesa::query()->where('estado', EstadoTraslado::Enviado->value)->orderBy('enviado_en')->get();
        $mapa = fn ($t) => ['uuid' => $t->uuid, 'folio' => $t->folio, 'monto' => Decimal::texto($t->monto), 'moneda' => $t->moneda, 'enviado_en' => $t->enviado_en?->toIso8601String()];

        return [
            'total' => Decimal::texto(Decimal::sumar($fondeos->map(fn (Fondeo $f) => $f->monto))),
            'fondeos' => $fondeos->map($mapa)->values()->all(),
            'remesas_total' => Decimal::texto(Decimal::sumar($remesas->map(fn (Remesa $r) => $r->monto))),
            'remesas' => $remesas->map($mapa)->values()->all(),
        ];
    }

    /**
     * @param  Builder<Fondeo>|Builder<Remesa>  $consulta
     * @return array<int, BigDecimal>
     */
    private function sumaPorCuenta($consulta, string $columna): array
    {
        return $consulta->toBase()
            ->whereNotNull($columna)
            ->groupBy($columna)
            ->selectRaw($columna === 'cuenta_bancaria_origen_id' ? 'cuenta_bancaria_origen_id AS cuenta, sum(monto)::text AS total' : 'destino_cuenta_bancaria_id AS cuenta, sum(monto)::text AS total')
            ->pluck('total', 'cuenta')
            ->map(fn ($v) => BigDecimal::of((string) $v))
            ->all();
    }
}
