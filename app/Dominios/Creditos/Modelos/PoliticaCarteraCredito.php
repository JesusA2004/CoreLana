<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\UsoSaldoAFavor;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Política de cartera por empresa (producto_crediticio_id NULL) o por producto (gana la del producto).
 * Sin fila aplican los valores por defecto (PoliticaCarteraCredito::porDefecto()).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $producto_crediticio_id
 * @property int $dias_traspaso_vencida
 * @property UsoSaldoAFavor $uso_saldo_a_favor
 * @property bool $regreso_vigente_requiere_pago_sostenido
 * @property int $pago_sostenido_periodos
 * @property BigDecimal $pago_sostenido_porcentaje_capital
 * @property string $pago_sostenido_modo
 * @property int|null $actualizado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PoliticaCarteraCredito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const MODOS = ['todos', 'cualquiera'];

    protected $table = 'politicas_cartera_credito';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'dias_traspaso_vencida' => 'integer',
            'uso_saldo_a_favor' => UsoSaldoAFavor::class,
            'regreso_vigente_requiere_pago_sostenido' => 'boolean',
            'pago_sostenido_periodos' => 'integer',
            'pago_sostenido_porcentaje_capital' => CastDecimal::class.':12',
        ];
    }

    /** Valores por defecto (sin fila configurada). */
    public static function porDefecto(): self
    {
        $p = new self;
        $p->forceFill([
            'dias_traspaso_vencida' => (int) config('creditos.dias_traspaso_vencida', 90),
            'uso_saldo_a_favor' => UsoSaldoAFavor::Conservar,
            'regreso_vigente_requiere_pago_sostenido' => true,
            'pago_sostenido_periodos' => 3,
            'pago_sostenido_porcentaje_capital' => BigDecimal::zero(),
            'pago_sostenido_modo' => 'todos',
        ]);

        return $p;
    }
}
