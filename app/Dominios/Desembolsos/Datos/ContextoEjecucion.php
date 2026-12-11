<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Datos de la ejecución que no están en la solicitud: quién opera, canal, fecha valor y medio.
 * $medio: ['tipo' => 'caja'|'cuenta_bancaria', 'id' => int, 'uuid' => ?string, 'cuenta' => código contable].
 *
 * @phpstan-type Medio array{tipo: string, id: int, uuid?: string|null, cuenta: string}
 */
final readonly class ContextoEjecucion
{
    /**
     * @param  array{tipo: string, id: int, uuid?: string|null, cuenta: string}  $medio
     * @param  array<string, mixed>  $metadatos
     */
    public function __construct(
        public User $operador,
        public string $canal,
        public CarbonImmutable $fechaValor,
        public CarbonImmutable $dispersadoEn,
        public array $medio,
        public ?int $cajaId = null,
        public ?int $sesionCajaId = null,
        public ?string $movimientoCajaUuid = null,
        public ?int $cuentaBancariaId = null,
        public ?int $intentoId = null,
        public ?string $referenciaBancaria = null,
        public ?string $claveRastreo = null,
        public ?int $rutaId = null,
        public ?int $coberturaId = null,
        public ?string $uuidOperacionCampo = null,
        public array $metadatos = [],
    ) {}
}
