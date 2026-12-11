<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Datos;

use App\Dominios\Seguridad\Enums\EstadoSesion;
use App\Dominios\Seguridad\Enums\TipoSesion;
use Carbon\CarbonImmutable;

/**
 * Vista unificada de un acceso de usuario: sesión web (tabla sessions) o sesión app (token Sanctum
 * de dispositivo), combinando el historial durable con los datos vivos (última actividad, IP).
 */
final readonly class SesionAcceso
{
    /**
     * @param  array{uuid: string|null, nombre: string|null, modelo: string|null, plataforma: string|null, version_app: string|null}|null  $dispositivo
     * @param  array{uuid: string, nombre: string}|null  $empresa
     * @param  array{uuid: string, nombre: string}|null  $cerradaPor
     */
    public function __construct(
        public string $uuid,
        public TipoSesion $tipo,
        public EstadoSesion $estado,
        public bool $esActual,
        public ?array $dispositivo,
        public ?string $navegador,
        public ?string $sistemaOperativo,
        public ?string $ip,
        public ?array $empresa,
        public CarbonImmutable $iniciadaEn,
        public ?CarbonImmutable $ultimaActividadEn,
        public ?CarbonImmutable $expiraEn,
        public ?CarbonImmutable $cerradaEn,
        public ?array $cerradaPor,
        public ?string $motivo,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid,
            'tipo' => $this->tipo->value,
            'estado' => $this->estado->value,
            'es_actual' => $this->esActual,
            'dispositivo' => $this->dispositivo,
            'navegador' => $this->navegador,
            'sistema_operativo' => $this->sistemaOperativo,
            'ip' => $this->ip,
            'empresa' => $this->empresa,
            'iniciada_en' => $this->iniciadaEn->toIso8601String(),
            'ultima_actividad_en' => $this->ultimaActividadEn?->toIso8601String(),
            'expira_en' => $this->expiraEn?->toIso8601String(),
            'cerrada_en' => $this->cerradaEn?->toIso8601String(),
            'cerrada_por' => $this->cerradaPor,
            'motivo' => $this->motivo,
        ];
    }
}
