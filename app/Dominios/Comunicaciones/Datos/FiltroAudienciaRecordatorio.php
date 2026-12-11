<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

use Carbon\CarbonImmutable;

/**
 * Filtros de audiencia de una programación (columna audiencia).
 *
 * Organizacionales (AND; lista vacía = sin restricción): sucursales, productos, grupos,
 * segmentos, estados del crédito.
 * Temporales (OR entre sí; al menos uno): días antes del vencimiento (0 = vence hoy),
 * días después del vencimiento, rango de días de atraso.
 */
final readonly class FiltroAudienciaRecordatorio
{
    /**
     * @param  list<string>  $sucursales  uuid de sucursales
     * @param  list<string>  $productos  uuid de productos crediticios
     * @param  list<string>  $grupos  uuid de grupos solidarios
     * @param  list<string>  $segmentos
     * @param  list<string>  $estadosCredito
     * @param  list<int>  $diasAntesVencimiento
     * @param  list<int>  $diasDespuesVencimiento
     */
    public function __construct(
        public array $sucursales = [],
        public array $productos = [],
        public array $grupos = [],
        public array $segmentos = [],
        public array $estadosCredito = [],
        public array $diasAntesVencimiento = [],
        public array $diasDespuesVencimiento = [],
        public ?int $atrasoMinimo = null,
        public ?int $atrasoMaximo = null,
    ) {}

    /**
     * @param  array<string, mixed>  $a
     */
    public static function desdeArreglo(array $a): self
    {
        $cadenas = fn (string $k): array => array_values(array_map('strval', (array) ($a[$k] ?? [])));
        $enteros = fn (string $k): array => array_values(array_map('intval', (array) ($a[$k] ?? [])));

        return new self(
            sucursales: $cadenas('sucursales'),
            productos: $cadenas('productos'),
            grupos: $cadenas('grupos'),
            segmentos: $cadenas('segmentos'),
            estadosCredito: $cadenas('estados_credito'),
            diasAntesVencimiento: $enteros('dias_antes_vencimiento'),
            diasDespuesVencimiento: $enteros('dias_despues_vencimiento'),
            atrasoMinimo: isset($a['atraso_minimo']) ? (int) $a['atraso_minimo'] : null,
            atrasoMaximo: isset($a['atraso_maximo']) ? (int) $a['atraso_maximo'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'sucursales' => $this->sucursales,
            'productos' => $this->productos,
            'grupos' => $this->grupos,
            'segmentos' => $this->segmentos,
            'estados_credito' => $this->estadosCredito,
            'dias_antes_vencimiento' => $this->diasAntesVencimiento,
            'dias_despues_vencimiento' => $this->diasDespuesVencimiento,
            'atraso_minimo' => $this->atrasoMinimo,
            'atraso_maximo' => $this->atrasoMaximo,
        ];
    }

    public function tieneCriterioTemporal(): bool
    {
        return $this->diasAntesVencimiento !== [] || $this->diasDespuesVencimiento !== []
            || $this->atrasoMinimo !== null || $this->atrasoMaximo !== null;
    }

    /**
     * Verificación defensiva en Comunicaciones (la implementación de Créditos ya debe filtrar).
     */
    public function admite(CuotaParaRecordatorio $c, CarbonImmutable $fechaReferencia): bool
    {
        $organizacional = ($this->sucursales === [] || in_array($c->sucursalUuid, $this->sucursales, true))
            && ($this->productos === [] || in_array($c->productoUuid, $this->productos, true))
            && ($this->grupos === [] || in_array($c->grupoUuid, $this->grupos, true))
            && ($this->segmentos === [] || in_array($c->segmento, $this->segmentos, true))
            && ($this->estadosCredito === [] || in_array($c->estadoCredito, $this->estadosCredito, true));

        if (! $organizacional) {
            return false;
        }

        if (! $this->tieneCriterioTemporal()) {
            return true;
        }

        // Fechas de negocio: se comparan como días de calendario (sin zona horaria).
        $vence = CarbonImmutable::parse(substr($c->fechaVencimiento, 0, 10), 'UTC');
        $hoy = CarbonImmutable::parse($fechaReferencia->toDateString(), 'UTC');
        $dias = (int) round($hoy->diffInDays($vence, false)); // >0 faltan días; <0 ya venció

        if ($dias >= 0 && in_array($dias, $this->diasAntesVencimiento, true)) {
            return true;
        }

        if ($dias < 0 && in_array(-$dias, $this->diasDespuesVencimiento, true)) {
            return true;
        }

        if ($this->atrasoMinimo !== null || $this->atrasoMaximo !== null) {
            return $c->diasAtraso >= ($this->atrasoMinimo ?? 1)
                && ($this->atrasoMaximo === null || $c->diasAtraso <= $this->atrasoMaximo);
        }

        return false;
    }
}
