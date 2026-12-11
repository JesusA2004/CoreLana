<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Reportes;

use App\Dominios\Cobranza\Enums\AlcanceMeta;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioMetas;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Definiciones\DefinicionReporteBase;
use App\Dominios\Reportes\Enums\TipoColumna;
use Illuminate\Validation\Rule;

/**
 * Reporte "Efectividad de cobranza" por gestor, ruta y sucursal de un periodo de cobranza (meta, cobrado
 * S/A/V, porcentajes y mora). Periodo cerrado: foto inmutable (resultados_efectividad); abierto: cálculo en
 * vivo. Filtro de sucursales del solicitante: sucursal = la propia; ruta = rutas de esas sucursales; gestor =
 * gestores con meta en esas sucursales.
 */
final class EfectividadCobranzaReporte extends DefinicionReporteBase
{
    public function __construct(private readonly ServicioMetas $metas) {}

    public function clave(): string
    {
        return 'efectividad_cobranza';
    }

    public function nombre(): string
    {
        return 'Efectividad de cobranza';
    }

    public function descripcion(): string
    {
        return 'Meta vs. cobrado (sano, atraso, vencido) y % de efectividad por gestor, ruta y sucursal.';
    }

    public function permiso(): string
    {
        return Permisos::EFECTIVIDAD_EXPORTAR;
    }

    public function reglas(): array
    {
        return [
            'periodo_uuid' => ['required', 'uuid'],
            'alcance' => ['nullable', Rule::enum(AlcanceMeta::class)],
        ];
    }

    public function columnas(): array
    {
        return [
            new Columna('alcance_tipo', 'Alcance'),
            new Columna('alcance_nombre', 'Nombre'),
            new Columna('monto_meta', 'Meta', TipoColumna::Monto),
            new Columna('cobrado_sano', 'Cobrado sano', TipoColumna::Monto),
            new Columna('cobrado_atraso', 'Cobrado atraso', TipoColumna::Monto),
            new Columna('cobrado_vencido', 'Cobrado vencido', TipoColumna::Monto),
            new Columna('cobrado_total', 'Cobrado total', TipoColumna::Monto),
            new Columna('porcentaje_sano', '% sano', TipoColumna::Porcentaje),
            new Columna('porcentaje_atraso', '% atraso', TipoColumna::Porcentaje),
            new Columna('porcentaje_vencido', '% vencido', TipoColumna::Porcentaje),
            new Columna('porcentaje_efectividad', '% efectividad', TipoColumna::Porcentaje),
            new Columna('mora', 'Mora', TipoColumna::Monto),
            new Columna('contratos_meta', 'Contratos con meta', TipoColumna::Entero),
            new Columna('contratos_cobrados', 'Contratos cobrados', TipoColumna::Entero),
        ];
    }

    public function nombreHoja(): string
    {
        return 'Efectividad';
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        /** @var PeriodoCobranza|null $periodo */
        $periodo = PeriodoCobranza::query()->withoutGlobalScopes()->where('empresa_id', $contexto->empresaId)->where('uuid', (string) $contexto->parametro('periodo_uuid'))->first();
        if ($periodo === null) {
            return;
        }
        $alcance = is_string($contexto->parametro('alcance')) ? AlcanceMeta::tryFrom((string) $contexto->parametro('alcance')) : null;
        $filas = $this->metas->efectividad($periodo, $alcance);

        if ($contexto->sucursales !== null) {
            $sucursales = array_map('intval', $contexto->sucursales);
            $rutas = array_map('intval', $contexto->db()->table('rutas')->where('empresa_id', $contexto->empresaId)->whereIn('sucursal_id', $sucursales)->pluck('id')->all());
            $gestores = array_map('intval', $contexto->db()->table('metas_cobranza_detalle')->where('empresa_id', $contexto->empresaId)
                ->where('periodo_id', $periodo->id)->whereIn('sucursal_id', $sucursales)->whereNotNull('gestor_id')->distinct()->pluck('gestor_id')->all());
            $permitidos = ['sucursal' => $sucursales, 'ruta' => $rutas, 'gestor' => $gestores];
            $filas = array_values(array_filter($filas, fn (array $f) => in_array($f['alcance_id'], $permitidos[$f['alcance_tipo']] ?? [], true)));
        }

        foreach (ServicioMetas::presentar($filas) as $f) {
            unset($f['alcance_uuid']);
            $f['alcance_nombre'] = (string) ($f['alcance_nombre'] ?? '');

            yield $f;
        }
    }
}
