<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\DefinicionKpi;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Definiciones de KPI versionadas (una sola definición declarativa por regla; docs/cortes.md §4).
 * Borrador editable → publicada (inmutable; cierra la vigencia de la versión anterior) → retirada.
 */
final class ServicioKpi
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * Versión publicada vigente de cada clave a la fecha.
     *
     * @return array<string, int>
     */
    public function vigentes(CarbonImmutable $fecha): array
    {
        $r = [];
        $filas = DefinicionKpi::query()->where('estado', 'publicada')
            ->where('vigente_desde', '<=', $fecha->toDateString())
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $fecha->toDateString()))
            ->orderBy('clave')->get(['clave', 'version']);
        foreach ($filas as $f) {
            $r[$f->clave] = $f->version;
        }

        return $r;
    }

    /**
     * @param  array{clave: string, nombre: string, descripcion?: string|null, formula: string, parametros?: array<string, mixed>, vigente_desde: string}  $datos
     */
    public function crear(array $datos, ?User $usuario): DefinicionKpi
    {
        return DB::transaction(function () use ($datos, $usuario) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['corelana.kpi.'.$datos['clave']]);
            $version = (int) DefinicionKpi::query()->where('clave', $datos['clave'])->max('version') + 1;
            $kpi = DefinicionKpi::query()->create([
                'clave' => $datos['clave'], 'version' => $version, 'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'] ?? null, 'formula' => $datos['formula'],
                'parametros' => $datos['parametros'] ?? [], 'estado' => 'borrador',
                'vigente_desde' => $datos['vigente_desde'], 'creada_por' => $usuario?->id,
            ]);
            $this->auditoria->registrar('reportes.kpi.crear', $kpi, null, ['clave' => $kpi->clave, 'version' => $version]);

            return $kpi;
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function actualizar(DefinicionKpi $kpi, array $datos): DefinicionKpi
    {
        if ($kpi->estado !== 'borrador') {
            throw ErrorReportes::estadoInvalido('la definición KPI', $kpi->estado, 'editar');
        }

        return DB::transaction(function () use ($kpi, $datos) {
            $antes = $kpi->only(['nombre', 'descripcion', 'formula', 'parametros', 'vigente_desde']);
            $kpi->fill(array_intersect_key($datos, array_flip(['nombre', 'descripcion', 'formula', 'parametros', 'vigente_desde'])))->save();
            $this->auditoria->registrar('reportes.kpi.actualizar', $kpi, $antes, $kpi->only(array_keys($antes)));

            return $kpi;
        });
    }

    public function publicar(DefinicionKpi $kpi, User $usuario): DefinicionKpi
    {
        if ($kpi->estado !== 'borrador') {
            throw ErrorReportes::estadoInvalido('la definición KPI', $kpi->estado, 'publicar');
        }

        return DB::transaction(function () use ($kpi, $usuario) {
            $anteriores = DefinicionKpi::query()->where('clave', $kpi->clave)->where('estado', 'publicada')->lockForUpdate()->get();
            foreach ($anteriores as $anterior) {
                if ($anterior->vigente_hasta !== null && $anterior->vigente_hasta->lessThan($kpi->vigente_desde)) {
                    continue;
                }
                if (! $anterior->vigente_desde->lessThan($kpi->vigente_desde)) {
                    throw new ErrorReportes('kpi_vigencia_invalida', 'La nueva versión debe iniciar después del inicio de la versión publicada vigente.');
                }
                $anterior->forceFill(['vigente_hasta' => $kpi->vigente_desde->subDay()])->save();
            }
            $kpi->forceFill(['estado' => 'publicada', 'publicada_en' => now(), 'publicada_por' => $usuario->id])->save();
            $this->auditoria->registrar('reportes.kpi.publicar', $kpi, null, ['clave' => $kpi->clave, 'version' => $kpi->version, 'vigente_desde' => $kpi->vigente_desde->toDateString()]);

            return $kpi;
        });
    }

    public function retirar(DefinicionKpi $kpi, User $usuario, CarbonImmutable $hasta): DefinicionKpi
    {
        if ($kpi->estado !== 'publicada') {
            throw ErrorReportes::estadoInvalido('la definición KPI', $kpi->estado, 'retirar');
        }

        return DB::transaction(function () use ($kpi, $hasta) {
            $kpi->forceFill(['estado' => 'retirada', 'vigente_hasta' => $hasta->max($kpi->vigente_desde)])->save();
            $this->auditoria->registrar('reportes.kpi.retirar', $kpi, null, ['vigente_hasta' => $kpi->vigente_hasta?->toDateString()]);

            return $kpi;
        });
    }

    /** Instala y publica la versión 1 de las definiciones base (idempotente por clave). */
    public function instalarBase(User $usuario): int
    {
        $n = 0;
        foreach (DefinicionesKpiBase::definiciones() as $d) {
            if (DefinicionKpi::query()->where('clave', $d['clave'])->exists()) {
                continue;
            }
            $this->publicar($this->crear($d + ['vigente_desde' => '2000-01-01'], $usuario), $usuario);
            $n++;
        }

        return $n;
    }
}
