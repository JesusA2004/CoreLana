<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Contratos\FuenteFlujoProyectado;
use App\Dominios\Tesoreria\Datos\FlujoProyectado;
use App\Dominios\Tesoreria\Enums\DestinoFondeo;
use App\Dominios\Tesoreria\Enums\EstadoTraslado;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\Remesa;
use Carbon\CarbonImmutable;

/**
 * Flujos ya comprometidos en tesorería: fondeos autorizados aún no enviados (salida bancaria)
 * y remesas enviadas aún no confirmadas (entrada bancaria esperada).
 */
final class FuenteFlujoTraslados implements FuenteFlujoProyectado
{
    public function __construct(private readonly RelojTesoreria $reloj) {}

    public function nombre(): string
    {
        return 'tesoreria.traslados';
    }

    public function proyectar(CarbonImmutable $desde, CarbonImmutable $hasta, string $moneda): iterable
    {
        $hoy = $this->reloj->hoy();
        $enRango = fn (CarbonImmutable $f) => $f->betweenIncluded($desde, $hasta);

        $fondeos = Fondeo::query()->where('moneda', $moneda)->where('estado', EstadoTraslado::Autorizado->value)
            ->where('destino_tipo', '<>', DestinoFondeo::CuentaBancaria->value)->orderBy('id')->get();
        foreach ($fondeos as $f) {
            $fecha = $f->fecha_valor !== null && $f->fecha_valor->greaterThan($hoy) ? $f->fecha_valor : $hoy;
            if ($enRango($fecha)) {
                yield new FlujoProyectado($fecha, SentidoMovimiento::Cargo, $f->monto, "Fondeo {$f->folio}", 'fondeo', $f->uuid);
            }
        }

        $remesas = Remesa::query()->where('moneda', $moneda)->where('estado', EstadoTraslado::Enviado->value)->orderBy('id')->get();
        foreach ($remesas as $r) {
            if ($enRango($hoy)) {
                yield new FlujoProyectado($hoy, SentidoMovimiento::Abono, $r->monto, "Remesa {$r->folio}", 'remesa', $r->uuid);
            }
        }
    }
}
