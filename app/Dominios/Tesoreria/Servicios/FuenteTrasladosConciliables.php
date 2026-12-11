<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\DestinoFondeo;
use App\Dominios\Tesoreria\Enums\EstadoTraslado;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Dominios\Tesoreria\Modelos\TrasladoTesoreria;
use Carbon\CarbonImmutable;

/**
 * Fondeos y remesas como operaciones conciliables:
 *  - fondeo:          cargo en la cuenta de origen (enviado o recibido)
 *  - fondeo_destino:  abono en la cuenta destino (fondeo entre cuentas bancarias)
 *  - remesa:          abono en la cuenta concentradora (enviada o confirmada)
 */
final class FuenteTrasladosConciliables implements FuenteOperacionesConciliables
{
    private const ESTADOS = [EstadoTraslado::Enviado->value, EstadoTraslado::Recibido->value];

    public function tipos(): array
    {
        return ['fondeo', 'fondeo_destino', 'remesa'];
    }

    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable
    {
        $enRango = fn (OperacionConciliable $o) => $o->fecha->betweenIncluded($desde, $hasta);

        foreach (Fondeo::query()->whereIn('estado', self::ESTADOS)->where('cuenta_bancaria_origen_id', $cuentaBancariaId)->get() as $f) {
            $op = $this->fondeoOrigen($f);
            if ($enRango($op)) {
                yield $op;
            }
        }
        foreach (Fondeo::query()->whereIn('estado', self::ESTADOS)->where('destino_tipo', DestinoFondeo::CuentaBancaria->value)->where('destino_cuenta_bancaria_id', $cuentaBancariaId)->get() as $f) {
            $op = $this->fondeoDestino($f);
            if ($enRango($op)) {
                yield $op;
            }
        }
        foreach (Remesa::query()->whereIn('estado', self::ESTADOS)->where('destino_cuenta_bancaria_id', $cuentaBancariaId)->get() as $r) {
            $op = $this->remesa($r);
            if ($enRango($op)) {
                yield $op;
            }
        }
    }

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable
    {
        return match ($tipo) {
            'fondeo' => ($f = Fondeo::query()->where('uuid', $uuid)->whereIn('estado', self::ESTADOS)->first()) !== null ? $this->fondeoOrigen($f) : null,
            'fondeo_destino' => ($f = Fondeo::query()->where('uuid', $uuid)->whereIn('estado', self::ESTADOS)->where('destino_tipo', DestinoFondeo::CuentaBancaria->value)->first()) !== null ? $this->fondeoDestino($f) : null,
            'remesa' => ($r = Remesa::query()->where('uuid', $uuid)->whereIn('estado', self::ESTADOS)->first()) !== null ? $this->remesa($r) : null,
            default => null,
        };
    }

    private function fecha(TrasladoTesoreria $t): CarbonImmutable
    {
        return $t->fecha_valor ?? ($t->enviado_en ?? CarbonImmutable::now())->startOfDay();
    }

    private function fondeoOrigen(Fondeo $f): OperacionConciliable
    {
        return new OperacionConciliable('fondeo', $f->id, $f->uuid, $f->cuenta_bancaria_origen_id, SentidoMovimiento::Cargo, $f->monto, $this->fecha($f), $f->referencia, "Fondeo {$f->folio}");
    }

    private function fondeoDestino(Fondeo $f): OperacionConciliable
    {
        return new OperacionConciliable('fondeo_destino', $f->id, $f->uuid, (int) $f->destino_cuenta_bancaria_id, SentidoMovimiento::Abono, $f->monto, $this->fecha($f), $f->referencia, "Fondeo recibido {$f->folio}");
    }

    private function remesa(Remesa $r): OperacionConciliable
    {
        return new OperacionConciliable('remesa', $r->id, $r->uuid, (int) $r->destino_cuenta_bancaria_id, SentidoMovimiento::Abono, $r->monto, $this->fecha($r), $r->referencia, "Remesa {$r->folio}");
    }
}
