<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Enums\TipoArqueo;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\ArqueoCaja;
use App\Dominios\Caja\Modelos\ArqueoDenominacion;
use App\Dominios\Caja\Modelos\Denominacion;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;

/**
 * Conteos por denominación (apertura, arqueos, cierre, entregas): validación contra el catálogo
 * activo de la moneda y registro inmutable del arqueo.
 */
final class ConteosCaja
{
    /**
     * @return list<array{denominacion: Denominacion, cantidad: int, importe: BigDecimal}>
     */
    public function resolver(string $moneda, ConteoEfectivo $conteo): array
    {
        $catalogo = Denominacion::query()->where('moneda', $moneda)->where('activa', true)->get()
            ->keyBy(fn (Denominacion $d) => $d->clave());

        $renglones = [];
        foreach ($conteo->renglones as $r) {
            $clave = $r['tipo']->value.':'.$r['valor'];
            $denominacion = $catalogo->get($clave)
                ?? throw new ErrorCaja('denominacion_invalida', "La denominación {$clave} no existe o no está activa para {$moneda}.");
            $renglones[] = ['denominacion' => $denominacion, 'cantidad' => $r['cantidad'], 'importe' => $r['valor']->multipliedBy($r['cantidad'])];
        }

        return $renglones;
    }

    /**
     * @param  list<array{denominacion: Denominacion, cantidad: int, importe: BigDecimal}>  $renglones
     */
    public function crearArqueo(SesionCaja $sesion, TipoArqueo $tipo, array $renglones, BigDecimal $esperado, BigDecimal $contado, User $usuario, ?int $supervisorId, ?int $ultimoMovimientoId, ?string $observaciones): ArqueoCaja
    {
        $arqueo = ArqueoCaja::query()->create([
            'sesion_id' => $sesion->id,
            'tipo' => $tipo,
            'efectivo_esperado' => Decimal::monto($esperado),
            'efectivo_contado' => Decimal::monto($contado),
            'diferencia' => Decimal::monto($contado->minus($esperado)),
            'contado_por' => $usuario->id,
            'supervisor_id' => $supervisorId,
            'ultimo_movimiento_id' => $ultimoMovimientoId,
            'observaciones' => $observaciones,
            'registrado_en' => Carbon::now(),
        ]);

        foreach ($renglones as $r) {
            if ($r['cantidad'] === 0) {
                continue;
            }
            ArqueoDenominacion::query()->create([
                'arqueo_id' => $arqueo->id,
                'denominacion_id' => $r['denominacion']->id,
                'cantidad' => $r['cantidad'],
                'importe' => $r['importe'],
            ]);
        }

        return $arqueo;
    }

    /**
     * @param  list<array{denominacion: Denominacion, cantidad: int, importe: BigDecimal}>  $renglones
     * @return list<array{tipo: string, valor: string, cantidad: int, importe: string}>
     */
    public static function paraComprobante(array $renglones): array
    {
        return array_values(array_map(fn (array $r) => [
            'tipo' => $r['denominacion']->tipo->value,
            'valor' => (string) $r['denominacion']->valor,
            'cantidad' => $r['cantidad'],
            'importe' => (string) $r['importe'],
        ], array_filter($renglones, fn (array $r) => $r['cantidad'] > 0)));
    }

    /**
     * @param  list<array{denominacion: Denominacion, cantidad: int, importe: BigDecimal}>  $renglones
     */
    public static function total(array $renglones): BigDecimal
    {
        $total = Decimal::monto('0');
        foreach ($renglones as $r) {
            $total = $total->plus($r['importe']);
        }

        return Decimal::monto($total);
    }
}
