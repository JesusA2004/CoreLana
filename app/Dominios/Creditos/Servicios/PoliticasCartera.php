<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\UsoSaldoAFavor;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\PoliticaCarteraCredito;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Resuelve la política de cartera de un crédito: la del producto, si existe; si no, la general de la
 * empresa; si no, los valores por defecto (90 días a vencida, conservar saldo a favor, pago sostenido
 * de 3 periodos exigido para regresar a vigente).
 */
final class PoliticasCartera
{
    public function para(Credito $credito): PoliticaCarteraCredito
    {
        return $this->deProducto($credito->producto_crediticio_id);
    }

    public function deProducto(?int $productoId): PoliticaCarteraCredito
    {
        /** @var PoliticaCarteraCredito|null $p */
        $p = PoliticaCarteraCredito::query()
            ->where(fn ($q) => $q->whereNull('producto_crediticio_id')->when($productoId !== null, fn ($q2) => $q2->orWhere('producto_crediticio_id', $productoId)))
            ->orderByRaw('producto_crediticio_id IS NULL')
            ->first();

        return $p ?? PoliticaCarteraCredito::porDefecto();
    }

    /**
     * Crea o actualiza la política (empresa si $productoId es null). Valida y audita.
     *
     * @param  array<string, mixed>  $datos
     */
    public function configurar(?int $productoId, array $datos, User $usuario): PoliticaCarteraCredito
    {
        $valores = $this->validar($datos);

        return DB::transaction(function () use ($productoId, $valores, $usuario): PoliticaCarteraCredito {
            /** @var PoliticaCarteraCredito|null $actual */
            $actual = PoliticaCarteraCredito::query()->where('producto_crediticio_id', $productoId)->lockForUpdate()->first();
            $antes = $actual?->only(array_keys($valores));
            $politica = $actual ?? new PoliticaCarteraCredito(['producto_crediticio_id' => $productoId]);
            $politica->forceFill($valores + ['actualizado_por' => $usuario->id])->save();
            app(Auditoria::class)->registrar('creditos.politica_cartera.configurada', $politica, $antes !== null ? array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : (string) $v, $antes) : null, array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : (string) $v, $valores));

            return $politica;
        });
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function validar(array $d): array
    {
        $base = PoliticaCarteraCredito::porDefecto();
        $dias = (int) ($d['dias_traspaso_vencida'] ?? $base->dias_traspaso_vencida);
        $uso = UsoSaldoAFavor::tryFrom((string) ($d['uso_saldo_a_favor'] ?? $base->uso_saldo_a_favor->value));
        $periodos = (int) ($d['pago_sostenido_periodos'] ?? $base->pago_sostenido_periodos);
        $pct = $d['pago_sostenido_porcentaje_capital'] ?? '0';
        $modo = (string) ($d['pago_sostenido_modo'] ?? 'todos');
        if (is_float($pct) || ! is_string($pct) && ! is_int($pct) || ! preg_match('/^\d+(\.\d{1,12})?$/', (string) $pct)) {
            throw new ErrorCredito('politica_invalida', 'El porcentaje de capital debe ser una fracción decimal en cadena (0.2 = 20 %).', [], 422);
        }
        $porcentaje = BigDecimal::of((string) $pct);
        if ($dias < 1 || $dias > 3650 || $uso === null || $periodos < 0 || $periodos > 60 || $porcentaje->isGreaterThan(1)
            || ! in_array($modo, PoliticaCarteraCredito::MODOS, true) || ($periodos === 0 && $porcentaje->isZero())) {
            throw new ErrorCredito('politica_invalida', 'Política de cartera inválida: revise días (1-3650), uso del saldo a favor, periodos (0-60), porcentaje (0-1) y modo; al menos un criterio de pago sostenido.', [], 422);
        }

        return [
            'dias_traspaso_vencida' => $dias,
            'uso_saldo_a_favor' => $uso,
            'regreso_vigente_requiere_pago_sostenido' => (bool) ($d['regreso_vigente_requiere_pago_sostenido'] ?? true),
            'pago_sostenido_periodos' => $periodos,
            'pago_sostenido_porcentaje_capital' => Decimal::de($porcentaje)->toScale(12),
            'pago_sostenido_modo' => $modo,
        ];
    }
}
