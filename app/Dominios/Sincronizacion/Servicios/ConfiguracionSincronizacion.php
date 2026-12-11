<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;

/**
 * Configuración por empresa del protocolo de sincronización (tabla configuraciones de Organización),
 * con valores por omisión. Claves editables por API (sincronizacion.configuracion.editar).
 */
final class ConfiguracionSincronizacion
{
    /**
     * clave => [tipo, valor por omisión, descripción, mínimo, máximo]
     *
     * @var array<string, array{0: TipoConfiguracion, 1: int|string|list<string>, 2: string, 3?: int, 4?: int}>
     */
    public const CLAVES = [
        'sincronizacion.lote.max_operaciones' => [TipoConfiguracion::Entero, 200, 'Máximo de operaciones por lote de subida', 1, 1000],
        'sincronizacion.lote.max_en_linea' => [TipoConfiguracion::Entero, 50, 'Lotes hasta este tamaño se aplican en la misma solicitud; mayores, en la cola sincronizacion', 0, 1000],
        'sincronizacion.operacion.max_intentos' => [TipoConfiguracion::Entero, 5, 'Intentos técnicos antes de pasar una operación a revisión', 1, 50],
        'sincronizacion.retencion_local_dias' => [TipoConfiguracion::Entero, 7, 'Días que el dispositivo conserva operaciones ya acusadas antes de depurarlas', 1, 90],
        'sincronizacion.app.version_minima' => [TipoConfiguracion::Texto, '1.0.0', 'Versión mínima de la app (semver); menor ⇒ actualización requerida'],
        'sincronizacion.paquete.limite_elementos' => [TipoConfiguracion::Entero, 500, 'Elementos máximos por sección y página del paquete', 10, 5000],
        'sincronizacion.reloj.tolerancia_segundos' => [TipoConfiguracion::Entero, 300, 'Desfase de reloj tolerado antes de observar la operación', 0, 86400],
        'sincronizacion.reintento.base_segundos' => [TipoConfiguracion::Entero, 15, 'Espera inicial de reintento (backoff exponencial con jitter)', 1, 3600],
        'sincronizacion.reintento.max_segundos' => [TipoConfiguracion::Entero, 900, 'Espera máxima entre reintentos', 1, 86400],
        'sincronizacion.folios.tamano_bloque' => [TipoConfiguracion::Entero, 100, 'Folios por bloque reservado (por omisión)', 1, 10000],
        'sincronizacion.folios.max_bloque' => [TipoConfiguracion::Entero, 1000, 'Máximo de folios por bloque', 1, 100000],
        'sincronizacion.folios.max_bloques_activos' => [TipoConfiguracion::Entero, 2, 'Bloques activos por dispositivo y serie', 1, 20],
        'sincronizacion.folios.series' => [TipoConfiguracion::Lista, ['ticket'], 'Series de folio de campo permitidas'],
    ];

    public function __construct(private readonly ServicioConfiguracion $configuracion) {}

    public function entero(int $empresaId, string $clave): int
    {
        $definicion = self::CLAVES[$clave];

        return $this->configuracion->entero($empresaId, $clave, (int) $definicion[1]);
    }

    public function texto(int $empresaId, string $clave): string
    {
        $valor = $this->configuracion->obtener($empresaId, $clave);

        $defecto = self::CLAVES[$clave][1];

        return is_string($valor) && $valor !== '' ? $valor : (is_array($defecto) ? implode(',', $defecto) : (string) $defecto);
    }

    /**
     * @return list<string>
     */
    public function lista(int $empresaId, string $clave): array
    {
        $valor = $this->configuracion->obtener($empresaId, $clave);
        $valor = is_array($valor) ? $valor : self::CLAVES[$clave][1];

        return array_values(array_map('strval', (array) $valor));
    }

    /**
     * @return array<string, mixed>
     */
    public function todas(int $empresaId): array
    {
        $resultado = [];
        foreach (self::CLAVES as $clave => $definicion) {
            $resultado[$clave] = match ($definicion[0]) {
                TipoConfiguracion::Entero => $this->entero($empresaId, $clave),
                TipoConfiguracion::Lista => $this->lista($empresaId, $clave),
                default => $this->texto($empresaId, $clave),
            };
        }

        return $resultado;
    }

    public function establecer(int $empresaId, string $clave, mixed $valor, int $usuarioId): void
    {
        $definicion = self::CLAVES[$clave];
        $this->configuracion->establecer($empresaId, $clave, $definicion[0], $valor, $usuarioId, $definicion[2]);
    }
}
