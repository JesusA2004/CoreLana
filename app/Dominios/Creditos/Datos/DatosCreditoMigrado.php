<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use Carbon\CarbonImmutable;

/**
 * Crédito vivo del sistema anterior (Lendus) a dar de alta en CoreLana con saldos de apertura a la
 * fecha de corte (docs/creditos.md «Créditos migrados»). Lo arma el dominio Migración con catálogos
 * ya mapeados (ids internos de la empresa en contexto); los montos son cadenas decimales.
 *
 * origenUuid: identificador estable de la fila de migración (idempotencia: repetir devuelve el crédito).
 */
final readonly class DatosCreditoMigrado
{
    /**
     * @param  list<DatosCuotaMigrada>  $cuotas  calendario remanente (cuotas con saldo al corte)
     * @param  list<string>  $etiquetas
     * @param  array<string, mixed>  $metadatos  datos de origen (días de atraso de Lendus, lote...) sin PII
     */
    public function __construct(
        public string $origenUuid,
        public string $numeroContrato,
        public ?string $numeroContratoOrigen,
        public int $clienteId,
        public int $personaId,
        public int $versionProductoId,
        public int $sucursalId,
        public int $promotorUsuarioId,
        public ?int $gestorUsuarioId,
        public EstadoCredito $estado,
        public CarbonImmutable $fechaCorte,
        public CarbonImmutable $fechaDesembolso,
        public string $monto,
        public string $desembolsoNeto,
        public string $tasaAnual,
        public string $tasaMoratoriaAnual,
        public Frecuencia $frecuencia,
        public int $plazo,
        public array $cuotas,
        public ?CarbonImmutable $fechaPrimerPago = null,
        public ?CarbonImmutable $fechaTraspasoVencida = null,
        public ?int $nodoId = null,
        public ?int $rutaId = null,
        public ?int $coordinadorUsuarioId = null,
        public int $ciclo = 1,
        public string $tipoCliente = 'nuevo',
        public ?string $cuota = null,
        public ?string $cuotaCargosCalendario = null,
        public ?string $subestatus = null,
        public ?string $comentario = null,
        public array $etiquetas = [],
        public ?int $usuarioId = null,
        public array $metadatos = [],
    ) {}
}
