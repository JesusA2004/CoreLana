<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Datos\ConfiguracionCalendario;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\CalendarioReporte;
use App\Dominios\Reportes\Modelos\PeriodoReporte;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/** Alta/configuración de calendarios de reporte y generación persistente de sus periodos. */
final class ServicioCalendarios
{
    public function __construct(private readonly GeneradorPeriodos $generador, private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function crear(array $datos, User $usuario): CalendarioReporte
    {
        return DB::transaction(function () use ($datos, $usuario) {
            if (! empty($datos['es_principal'])) {
                CalendarioReporte::query()->where('es_principal', true)->update(['es_principal' => false]);
            }
            $calendario = CalendarioReporte::query()->create($datos + ['creado_por' => $usuario->id]);
            $this->auditoria->registrar('reportes.calendario.crear', $calendario, null, $calendario->only(['clave', 'tipo', 'es_principal']));

            return $calendario;
        });
    }

    /**
     * Solo cambian nombre, principal, activo y nombres de periodos si ya hay periodos generados (las
     * reglas de fechas no se alteran para no mover periodos existentes).
     *
     * @param  array<string, mixed>  $datos
     */
    public function actualizar(CalendarioReporte $calendario, array $datos): CalendarioReporte
    {
        return DB::transaction(function () use ($calendario, $datos) {
            $reglas = ['tipo', 'dia_inicio_semana', 'fecha_ancla', 'periodo_semana_extra'];
            if (array_intersect(array_keys($datos), $reglas) !== [] && $calendario->periodos()->exists()) {
                throw new ErrorReportes('calendario_con_periodos', 'El calendario ya tiene periodos generados: sus reglas de fechas no se modifican (cree otro calendario).', null, 409);
            }
            if (! empty($datos['es_principal'])) {
                CalendarioReporte::query()->where('es_principal', true)->whereKeyNot($calendario->id)->update(['es_principal' => false]);
            }
            $antes = $calendario->only(array_keys($datos));
            $calendario->fill($datos)->save();
            $this->auditoria->registrar('reportes.calendario.actualizar', $calendario, $antes, $calendario->only(array_keys($datos)));

            return $calendario;
        });
    }

    /**
     * Genera (idempotente) los periodos del año; devuelve los periodos del año.
     *
     * @return list<PeriodoReporte>
     */
    public function generar(CalendarioReporte $calendario, int $anio): array
    {
        return DB::transaction(function () use ($calendario, $anio) {
            foreach ($this->generador->generar(ConfiguracionCalendario::desdeModelo($calendario), $anio) as $p) {
                if (! PeriodoReporte::query()->where('calendario_id', $calendario->id)->where('clave', $p['clave'])->exists()) {
                    PeriodoReporte::query()->create($p + ['calendario_id' => $calendario->id, 'estado' => 'abierto']);
                }
            }
            $this->auditoria->registrar('reportes.calendario.generar_periodos', $calendario, null, ['anio' => $anio]);

            return array_values(PeriodoReporte::query()->where('calendario_id', $calendario->id)->where('anio', $anio)->orderBy('numero')->get()->all());
        });
    }

    public function cerrarPeriodo(PeriodoReporte $periodo, User $usuario): PeriodoReporte
    {
        if ($periodo->estado === 'cerrado') {
            return $periodo;
        }

        return DB::transaction(function () use ($periodo, $usuario) {
            $periodo->forceFill(['estado' => 'cerrado', 'cerrado_en' => now(), 'cerrado_por' => $usuario->id])->save();
            $this->auditoria->registrar('reportes.periodo.cerrar', $periodo->calendario, null, ['periodo' => $periodo->clave]);

            return $periodo;
        });
    }
}
