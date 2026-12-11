<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ConfiguracionMotorCredito;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Utilidades compartidas por las acciones: carga, bloqueo en orden (créditos por id ascendente →
 * solicitud) y número de autorizaciones requeridas.
 */
final class ApoyoSolicitudes
{
    public function __construct(private readonly ConfiguracionMotorCredito $configuracion) {}

    public function buscar(string $uuid): SolicitudReestructura
    {
        /** @var SolicitudReestructura|null $s */
        $s = SolicitudReestructura::query()->where('uuid', $uuid)->first();

        return $s ?? throw ErrorReestructura::noEncontrada();
    }

    /** @return Collection<int, Credito> */
    public function creditos(SolicitudReestructura $s): Collection
    {
        return $s->creditos()->get();
    }

    /**
     * Bloquea (FOR UPDATE) los créditos de la solicitud por id ascendente y después la solicitud.
     * Orden único del dominio para evitar interbloqueos con Créditos/Pagos/Desembolsos.
     *
     * @param  list<int>  $extra  créditos adicionales (p. ej. el crédito nuevo)
     * @return Collection<int, Credito>
     */
    public function bloquear(SolicitudReestructura $s, array $extra = []): Collection
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('El bloqueo de la solicitud requiere transacción.');
        }
        $ids = DB::table('solicitudes_reestructura_creditos')->where('solicitud_reestructura_id', $s->id)->pluck('credito_id')->map(fn ($v) => (int) $v)->all();
        $todos = array_values(array_unique([...$ids, ...$extra]));
        sort($todos);
        Credito::query()->whereIn('id', $todos)->orderBy('id')->lockForUpdate()->get(['id']);
        SolicitudReestructura::query()->whereKey($s->id)->lockForUpdate()->first(['id']);
        $s->refresh();

        return $this->creditos($s);
    }

    /** Días de atraso a la fecha: desde el vencimiento más antiguo con saldo (cálculo vivo, no la foto de saldos). */
    public static function diasVencido(Credito $c, CarbonImmutable $fecha): int
    {
        $venc = DB::table('cuotas as cu')->join('conceptos_cuota as cc', 'cc.cuota_id', '=', 'cu.id')
            ->where('cu.credito_id', $c->id)->where('cu.vigente', true)->where('cc.saldo', '>', 0)
            ->where('cu.fecha_vencimiento', '<', $fecha->toDateString())->min('cu.fecha_vencimiento');

        return $venc === null ? 0 : (int) CarbonImmutable::parse((string) $venc)->diffInDays($fecha);
    }

    /** Autorizaciones requeridas (dual por política de empresa / producto). */
    public function autorizacionesRequeridas(SolicitudReestructura $s, BigDecimal $monto, ?Credito $principal): int
    {
        $politica = PoliticaReestructura::vigente();

        return match ($s->tipo) {
            TipoReestructura::Condonacion => $monto->isGreaterThan($politica->limite_dual_condonacion) ? 2 : 1,
            TipoReestructura::Castigo => $monto->isGreaterThan($politica->limite_dual_castigo) ? 2 : 1,
            TipoReestructura::Reestructura => $principal !== null && ($this->configuracion->versionProducto($principal)->politica->reestructura_requiere_comite ?? false) ? 2 : 1,
            default => 1,
        };
    }
}
