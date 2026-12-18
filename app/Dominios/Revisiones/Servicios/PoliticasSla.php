<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Modelos\PoliticaSlaRevision;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * SLA por tipo de caso: política de la empresa (politicas_sla_revision) o el valor por omisión de la fuente.
 * Escalamiento al gerente por omisión: igual a las horas de atención.
 */
final class PoliticasSla
{
    public function __construct(
        private readonly RegistroFuentesRevision $fuentes,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @return array{horas_atencion: int, horas_escalamiento: int, prioridad: int|null, activa: bool, configurada: bool}
     */
    public function de(FuenteCasosRevision|string $fuente): array
    {
        $tipo = is_string($fuente) ? $fuente : $fuente->tipo();
        $fuente = is_string($fuente) ? $this->fuentes->buscar($fuente) : $fuente;
        $porOmision = max(1, $fuente?->slaHorasPorOmision() ?? 24);

        /** @var PoliticaSlaRevision|null $p */
        $p = PoliticaSlaRevision::query()->where('tipo', $tipo)->first();

        return $p === null
            ? ['horas_atencion' => $porOmision, 'horas_escalamiento' => $porOmision, 'prioridad' => null, 'activa' => true, 'configurada' => false]
            : ['horas_atencion' => $p->horas_atencion, 'horas_escalamiento' => $p->horas_escalamiento, 'prioridad' => $p->prioridad, 'activa' => $p->activa, 'configurada' => true];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function todas(): array
    {
        $resultado = [];
        foreach ($this->fuentes->todas() as $tipo => $fuente) {
            $resultado[] = ['tipo' => $tipo, 'descripcion' => $fuente->descripcion(), 'sla_horas_por_omision' => $fuente->slaHorasPorOmision()] + $this->de($fuente);
        }

        return $resultado;
    }

    /**
     * @param  array{horas_atencion: int, horas_escalamiento?: int|null, prioridad?: int|null, activa?: bool|null}  $datos
     * @return array<string, mixed>
     */
    public function establecer(string $tipo, array $datos, User $usuario): array
    {
        $fuente = $this->fuentes->exigir($tipo);

        return DB::transaction(function () use ($fuente, $tipo, $datos, $usuario): array {
            /** @var PoliticaSlaRevision|null $p */
            $p = PoliticaSlaRevision::query()->where('tipo', $tipo)->lockForUpdate()->first();
            $antes = $p?->only(['horas_atencion', 'horas_escalamiento', 'prioridad', 'activa']);
            $p ??= new PoliticaSlaRevision(['tipo' => $tipo]);
            $p->fill([
                'horas_atencion' => $datos['horas_atencion'],
                'horas_escalamiento' => $datos['horas_escalamiento'] ?? $datos['horas_atencion'],
                'prioridad' => $datos['prioridad'] ?? null,
                'activa' => $datos['activa'] ?? true,
                'actualizado_por' => $usuario->id,
            ])->save();
            $this->auditoria->registrar('revisiones.sla.establecer', $p, $antes, $p->only(['horas_atencion', 'horas_escalamiento', 'prioridad', 'activa']), ['tipo' => $tipo]);

            // Recalcula el vencimiento de los casos vigentes del tipo (la antigüedad no cambia).
            DB::update(
                "UPDATE casos_revision SET vence_en = ocurrido_en + make_interval(hours => ?), updated_at = now()
                  WHERE empresa_id = ? AND tipo = ? AND estado IN ('abierto','asignado')",
                [$p->horas_atencion, $p->empresa_id, $tipo]
            );

            return ['tipo' => $tipo, 'descripcion' => $fuente->descripcion(), 'sla_horas_por_omision' => $fuente->slaHorasPorOmision()] + $this->de($fuente);
        });
    }
}
