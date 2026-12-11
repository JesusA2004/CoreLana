<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Seguridad\Modelos\AsignacionOrganizacional;
use Carbon\CarbonImmutable;

/**
 * Sección "impresion" del paquete offline del gestor (ADR 0007). La incluye Sincronización
 * móvil; contrato JSON en docs/impresion.md §Paquete offline.
 *
 * Por cada tipo de comprobante: la versión vigente para la sucursal del usuario (variante
 * de sucursal o, si no hay, la de la empresa), más los raster de los recursos citados.
 * `huella` cambia si y solo si cambia el contenido: permite sincronización incremental.
 */
final class ProveedorPaqueteImpresion
{
    public const VERSION_CONTRATO = 1;

    public function __construct(
        private readonly ResolutorPlantilla $resolutor,
        private readonly RecursosRaster $recursos,
    ) {}

    /**
     * @return array{version_contrato: int, generado_en: string, sucursal: string|null, huella: string, plantillas: list<array<string, mixed>>, recursos: object}
     */
    public function construir(int $usuarioId, ?int $sucursalId = null, ?CarbonImmutable $momento = null): array
    {
        $momento ??= CarbonImmutable::now();
        $sucursalId ??= $this->sucursalDe($usuarioId);

        $plantillas = [];
        $uuids = [];
        foreach (TipoComprobante::cases() as $tipo) {
            $version = $this->resolutor->vigente($tipo, $sucursalId, $momento);
            if ($version === null) {
                continue;
            }
            $plantillas[] = [
                'tipo_comprobante' => $tipo->value,
                'plantilla' => $version->plantilla->uuid,
                'nombre' => $version->plantilla->nombre,
                'de_sucursal' => $version->plantilla->sucursal_id !== null,
                'version' => $version->version,
                'version_uuid' => $version->uuid,
                'ancho_papel' => $version->ancho_papel,
                'vigente_desde' => $version->vigente_desde->toIso8601String(),
                'hash_diseno' => $version->hash_diseno,
                'diseno' => $version->diseno,
            ];
            array_push($uuids, ...$version->recursos);
        }
        $recursos = $this->recursos->cargar(array_values(array_unique($uuids)));
        ksort($recursos);

        $huella = hash('sha256', (string) json_encode([
            array_map(fn (array $p) => [$p['tipo_comprobante'], $p['version_uuid'], $p['hash_diseno']], $plantillas),
            array_map(fn (array $r) => $r['sha256'], $recursos),
        ]));

        return [
            'version_contrato' => self::VERSION_CONTRATO,
            'generado_en' => $momento->toIso8601String(),
            'sucursal' => $sucursalId === null ? null : Sucursal::query()->whereKey($sucursalId)->value('uuid'),
            'huella' => $huella,
            'plantillas' => $plantillas,
            'recursos' => (object) $recursos,
        ];
    }

    private function sucursalDe(int $usuarioId): ?int
    {
        $id = AsignacionOrganizacional::query()->vigentes()
            ->where('usuario_id', $usuarioId)->whereNotNull('sucursal_id')
            ->orderBy('id')->value('sucursal_id');

        return $id === null ? null : (int) $id;
    }
}
