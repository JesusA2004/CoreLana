<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Enums\EstadoCorte;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\Corte;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cierre de cortes (ADR 0005, docs/cortes.md §2):
 *  1. Fija el instante de cierre (cerrado_en = now) y pasa el corte a `cerrando` (transacción corta).
 *  2. Cada FuenteMovimientosCorte del tipo asigna corte_id a sus movimientos SIN corte con
 *     registrado_en <= cerrado_en (por lotes). Los registrados después quedan para el siguiente corte.
 *  3. Cada ProveedorSnapshotCorte genera su foto (idempotente); en cartera se arma el agregado
 *     corte × sucursal × gestor × producto × bucket.
 *  4. Pasa a `cerrado` (inmutable por trigger), con versiones de KPI vigentes, auditoría y evento
 *     outbox reportes.corte_cerrado.
 * Si falla entre 2 y 4, el corte queda `cerrando` y una nueva ejecución lo retoma con el MISMO instante.
 * Nunca se reabre un corte: las correcciones van en un corte correctivo (corte_corrige_id).
 */
final class ServicioCortes
{
    public function __construct(
        private readonly RegistroFuentesCorte $fuentes,
        private readonly ServicioKpi $kpi,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function cerrar(TipoCorte $tipo, CarbonImmutable $fecha, ?User $usuario = null, ?Corte $corrige = null, ?string $observaciones = null): Corte
    {
        $corte = $this->prepararCierre($tipo, $fecha->startOfDay(), $usuario, $corrige, $observaciones);
        if ($corte->estado === EstadoCorte::Cerrado) {
            return $corte;
        }
        /** @var CarbonImmutable $instante */
        $instante = $corte->cerrado_en;

        $movimientos = [];
        foreach ($this->fuentes->fuentes($tipo) as $fuente) {
            $movimientos[$fuente->clave()] = $fuente->asignarCorte($corte->empresa_id, $corte->id, $instante);
        }

        $snapshots = [];
        foreach ($this->fuentes->proveedores($tipo) as $proveedor) {
            $resultado = $proveedor->generar($corte);
            DB::transaction(function () use ($corte, $proveedor, $resultado) {
                DB::table('snapshots_corte')->where('corte_id', $corte->id)->where('proveedor', $proveedor->clave())->delete();
                DB::table('snapshots_corte')->insert([
                    'empresa_id' => $corte->empresa_id, 'corte_id' => $corte->id, 'proveedor' => $proveedor->clave(),
                    'filas' => $resultado->filas, 'sumas_control' => json_encode($resultado->sumasControl, JSON_THROW_ON_ERROR), 'generado_en' => now(),
                ]);
            });
            $snapshots[$proveedor->clave()] = $resultado->filas;
        }
        if ($tipo === TipoCorte::Cartera) {
            $this->agregarCartera($corte);
        }

        return DB::transaction(function () use ($corte, $movimientos, $snapshots, $usuario) {
            /** @var Corte $c */
            $c = Corte::query()->whereKey($corte->id)->lockForUpdate()->firstOrFail();
            $resumenPrevio = $c->resumen ?? [];
            $c->forceFill([
                'estado' => EstadoCorte::Cerrado,
                'finalizado_en' => now(),
                'resumen' => [
                    'movimientos' => array_merge($resumenPrevio['movimientos'] ?? [], $movimientos),
                    'snapshots' => $snapshots,
                ],
            ])->save();
            $this->historial($c, EstadoCorte::Cerrando, EstadoCorte::Cerrado, $usuario?->id, ['movimientos' => $movimientos, 'snapshots' => $snapshots]);
            $this->auditoria->registrar('reportes.corte.cerrar', $c, null, ['tipo' => $c->tipo->value, 'fecha_corte' => $c->fecha_corte->toDateString()], ['movimientos' => $movimientos, 'snapshots' => $snapshots]);
            app(Outbox::class)->registrar('reportes.corte_cerrado', 'corte', $c->id, [
                'corte_uuid' => $c->uuid, 'tipo' => $c->tipo->value, 'fecha_corte' => $c->fecha_corte->toDateString(),
                'cerrado_en' => $c->cerrado_en?->toIso8601String(), 'versiones_kpi' => $c->versiones_kpi,
            ]);

            return $c;
        });
    }

    private function prepararCierre(TipoCorte $tipo, CarbonImmutable $fecha, ?User $usuario, ?Corte $corrige, ?string $observaciones): Corte
    {
        return DB::transaction(function () use ($tipo, $fecha, $usuario, $corrige, $observaciones) {
            // Serializa cierres del mismo tipo en la empresa.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['corelana.cortes.'.$this->contexto->idRequerido().'.'.$tipo->value]);

            $existente = Corte::query()->where('tipo', $tipo->value)->where('fecha_corte', $fecha->toDateString())->lockForUpdate()->first();
            if ($existente !== null && $existente->estado !== EstadoCorte::Abierto) {
                return $existente; // cerrado: idempotente; cerrando: se reanuda con su instante
            }

            $ultimo = Corte::query()->where('tipo', $tipo->value)->where('estado', EstadoCorte::Cerrado->value)->orderByDesc('fecha_corte')->first();
            if ($ultimo !== null && ! $fecha->greaterThan($ultimo->fecha_corte)) {
                throw new ErrorReportes('corte_fecha_invalida', 'La fecha de corte debe ser posterior al último corte cerrado ('.$ultimo->fecha_corte->toDateString().'); los cortes cerrados no se reabren.', ['ultimo' => $ultimo->fecha_corte->toDateString()], 409);
            }
            $activo = $existente ?? Corte::query()->where('tipo', $tipo->value)->whereIn('estado', [EstadoCorte::Abierto->value, EstadoCorte::Cerrando->value])->lockForUpdate()->first();
            if ($activo !== null && $activo->estado === EstadoCorte::Cerrando) {
                throw new ErrorReportes('corte_en_cierre', 'Hay un corte de este tipo en cierre ('.$activo->fecha_corte->toDateString().'); termine ese cierre primero.', null, 409);
            }
            if ($corrige !== null && ($corrige->estado !== EstadoCorte::Cerrado || $corrige->tipo !== $tipo)) {
                throw new ErrorReportes('corte_corrige_invalido', 'El corte corregido debe estar cerrado y ser del mismo tipo.');
            }

            $corte = $activo ?? Corte::query()->create([
                'tipo' => $tipo,
                'secuencia' => (int) Corte::query()->where('tipo', $tipo->value)->max('secuencia') + 1,
                'fecha_corte' => $fecha->toDateString(),
                'desde' => $ultimo?->fecha_corte->addDay()->toDateString(),
                'estado' => EstadoCorte::Abierto,
                'abierto_en' => now(),
            ]);
            if ($activo === null) {
                $this->historial($corte, null, EstadoCorte::Abierto, $usuario?->id);
            }

            $periodo = DB::table('periodos_reporte as p')->join('calendarios_reporte as c', 'c.id', '=', 'p.calendario_id')
                ->where('p.empresa_id', $corte->empresa_id)->where('c.es_principal', true)
                ->where('p.desde', '<=', $fecha->toDateString())->where('p.hasta', '>=', $fecha->toDateString())
                ->first(['p.id', 'p.calendario_id']);

            $corte->forceFill([
                'fecha_corte' => $fecha->toDateString(),
                'estado' => EstadoCorte::Cerrando,
                'cerrado_en' => CarbonImmutable::now(),
                'cerrado_por' => $usuario?->id,
                'versiones_kpi' => $this->kpi->vigentes($fecha),
                'calendario_id' => $periodo?->calendario_id,
                'periodo_id' => $periodo?->id,
                'corte_corrige_id' => $corrige?->id,
                'observaciones' => $observaciones,
            ])->save();
            $this->historial($corte, EstadoCorte::Abierto, EstadoCorte::Cerrando, $usuario?->id, ['cerrado_en' => $corte->cerrado_en?->toIso8601String()]);

            return $corte->refresh();
        });
    }

    private function agregarCartera(Corte $corte): void
    {
        DB::transaction(function () use ($corte) {
            DB::table('agregados_corte_cartera')->where('corte_id', $corte->id)->delete();
            DB::insert(
                'INSERT INTO agregados_corte_cartera (empresa_id, corte_id, fecha_corte, sucursal_id, gestor_colaborador_id, producto_id, bucket,
                    contratos, saldo_capital, saldo_actual, cartera_vencida, capital_atrasado, total_atrasado)
                 SELECT empresa_id, corte_id, fecha_corte, sucursal_id, gestor_colaborador_id, producto_id, bucket,
                    COUNT(*), SUM(saldo_capital), SUM(saldo_actual), SUM(cartera_vencida), SUM(capital_atrasado), SUM(total_atrasado)
                 FROM snapshots_cartera WHERE corte_id = ? AND fecha_corte = ?
                 GROUP BY empresa_id, corte_id, fecha_corte, sucursal_id, gestor_colaborador_id, producto_id, bucket',
                [$corte->id, $corte->fecha_corte->toDateString()],
            );
        });
    }

    /**
     * @param  array<string, mixed>|null  $datos
     */
    private function historial(Corte $corte, ?EstadoCorte $anterior, EstadoCorte $nuevo, ?int $usuarioId, ?array $datos = null): void
    {
        DB::table('historial_estados_corte')->insert([
            'empresa_id' => $corte->empresa_id, 'corte_id' => $corte->id, 'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $nuevo->value, 'usuario_id' => $usuarioId,
            'datos' => $datos !== null ? json_encode($datos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null, 'created_at' => now(),
        ]);
    }
}
