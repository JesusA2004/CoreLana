<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoPlanRotacion;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\MovimientoPlanRotacion;
use App\Dominios\Rutas\Modelos\PlanRotacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Trabajos\EjecutarPlanRotacion;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Planes de rotación de titulares entre rutas: crear → validar → autorizar (≠ creador) → ejecutar.
 *
 * Ejecución: UNA transacción; bloquea el plan y las rutas en orden de id; revalida con los datos
 * bloqueados; aplica los movimientos en el orden calculado con ServicioRutas::asignarGestor (cierra y
 * abre historial_asignaciones_ruta); fuerza la verificación de la restricción diferible
 * rutas_titular_una_ruta antes de confirmar; registra rutas.rotacion_ejecutada en el Outbox.
 * Planes grandes (> rutas.rotacion.movimientos_sincronos_max) se ejecutan en la cola 'operaciones'.
 *
 * Progreso: dentro de la transacción las filas no son visibles a otras conexiones, así que el avance
 * (procesados/total) se publica en caché (store por defecto; 'file' si el default es 'database').
 */
final class ServicioRotaciones
{
    public const EVENTO_EJECUTADA = 'rutas.rotacion_ejecutada';

    public function __construct(
        private readonly ValidadorRotacion $validador,
        private readonly ServicioRutas $rutas,
        private readonly ConfiguracionRutas $config,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
    ) {}

    /**
     * @param  list<array{ruta_id: int, gestor_entrante_id: int|null}>  $movimientos
     */
    public function crear(array $movimientos, CarbonImmutable $fechaEfectiva, string $motivo, bool $permiteSinAsignar, User $actor): PlanRotacionRuta
    {
        return DB::transaction(function () use ($movimientos, $fechaEfectiva, $motivo, $permiteSinAsignar, $actor): PlanRotacionRuta {
            $plan = PlanRotacionRuta::query()->create([
                'folio' => $this->folios->siguiente('rutas.rotacion', '', 'ROT-', 6),
                'estado' => EstadoPlanRotacion::Borrador,
                'fecha_efectiva' => $fechaEfectiva,
                'motivo' => $motivo,
                'permite_sin_asignar' => $permiteSinAsignar,
                'creado_por' => $actor->id,
                'total' => count($movimientos),
            ]);
            $this->guardarMovimientos($plan, $movimientos);
            $this->auditoria->registrar('rutas.rotacion.creada', $plan, null, ['movimientos' => count($movimientos)]);

            return $plan;
        });
    }

    /**
     * Valida y guarda el resultado. Sin errores ⇒ validado; con errores ⇒ borrador. Revalidar anula
     * una autorización previa (el plan pudo cambiar de contexto).
     *
     * @return array<string, mixed>
     */
    public function validar(PlanRotacionRuta $plan, User $actor): array
    {
        return DB::transaction(function () use ($plan, $actor): array {
            $plan = $this->bloquear($plan);
            $this->exigir($plan, [EstadoPlanRotacion::Borrador, EstadoPlanRotacion::Validado, EstadoPlanRotacion::Fallido]);

            $resultado = $this->validador->validar($plan);
            $this->validador->guardarOrden($plan, $resultado);

            $plan->resultado_validacion = $resultado;
            $plan->estado = $resultado['valido'] ? EstadoPlanRotacion::Validado : EstadoPlanRotacion::Borrador;
            $plan->validado_por = $actor->id;
            $plan->validado_en = CarbonImmutable::now();
            $plan->autorizado_por = null;
            $plan->autorizado_en = null;
            $plan->error = null;
            $plan->procesados = 0;
            $plan->save();
            $this->auditoria->registrar('rutas.rotacion.validada', $plan, null, null, ['valido' => $resultado['valido'], 'errores' => count($resultado['errores'])]);

            return $resultado;
        });
    }

    public function autorizar(PlanRotacionRuta $plan, User $autorizador): PlanRotacionRuta
    {
        return DB::transaction(function () use ($plan, $autorizador): PlanRotacionRuta {
            $plan = $this->bloquear($plan);
            $this->exigir($plan, [EstadoPlanRotacion::Validado]);

            if ($plan->autorizado_por !== null) {
                throw new ErrorRutas('plan_ya_autorizado', 'El plan ya está autorizado.', 409);
            }

            if ($plan->creado_por === $autorizador->id) {
                throw new ErrorRutas('segregacion', 'Quien crea el plan no puede autorizarlo.', 403);
            }

            $plan->autorizado_por = $autorizador->id;
            $plan->autorizado_en = CarbonImmutable::now();
            $plan->save();
            $this->auditoria->registrar('rutas.rotacion.autorizada', $plan);

            return $plan;
        });
    }

    public function cancelar(PlanRotacionRuta $plan, User $actor, ?string $motivo): PlanRotacionRuta
    {
        return DB::transaction(function () use ($plan, $actor, $motivo): PlanRotacionRuta {
            $plan = $this->bloquear($plan);
            $this->exigir($plan, [EstadoPlanRotacion::Borrador, EstadoPlanRotacion::Validado]);
            $plan->estado = EstadoPlanRotacion::Cancelado;
            $plan->save();
            $this->auditoria->registrar('rutas.rotacion.cancelada', $plan, null, null, ['motivo' => $motivo, 'por' => $actor->id]);

            return $plan;
        });
    }

    /**
     * Pasa el plan a 'ejecutando' (idempotente por estado). Devuelve true si debe ejecutarse en línea;
     * false si ya estaba en curso/terminado o si se encoló.
     */
    public function solicitarEjecucion(PlanRotacionRuta $plan, User $actor): bool
    {
        return DB::transaction(function () use ($plan, $actor): bool {
            $plan = $this->bloquear($plan);

            if (in_array($plan->estado, [EstadoPlanRotacion::Ejecutando, EstadoPlanRotacion::Ejecutado], true)) {
                return false;
            }

            $this->exigir($plan, [EstadoPlanRotacion::Validado]);

            if ($plan->autorizado_por === null) {
                throw new ErrorRutas('plan_sin_autorizar', 'El plan debe estar autorizado.', 409);
            }

            if ($plan->fecha_efectiva->greaterThan(CarbonImmutable::now())) {
                throw new ErrorRutas('fecha_no_alcanzada', 'La fecha efectiva del plan aún no llega.', 409);
            }

            $plan->estado = EstadoPlanRotacion::Ejecutando;
            $plan->ejecutado_por = $actor->id;
            $plan->ejecucion_iniciada_en = CarbonImmutable::now();
            $plan->total = $plan->movimientos()->count();
            $plan->procesados = 0;
            $plan->save();
            $this->publicarProgreso($plan, 0);

            if ($plan->total > $this->config->entero($plan->empresa_id, 'rutas.rotacion.movimientos_sincronos_max')) {
                EjecutarPlanRotacion::dispatch($plan->empresa_id, $plan->id)->onQueue('operaciones')->afterCommit();

                return false;
            }

            return true;
        });
    }

    /**
     * Ejecuta un plan en estado 'ejecutando'. Si falla, revierte todo y deja el plan 'fallido'.
     */
    public function ejecutar(int $planId): PlanRotacionRuta
    {
        try {
            return DB::transaction(function () use ($planId): PlanRotacionRuta {
                /** @var PlanRotacionRuta $plan */
                $plan = PlanRotacionRuta::query()->whereKey($planId)->lockForUpdate()->firstOrFail();

                if ($plan->estado !== EstadoPlanRotacion::Ejecutando) {
                    return $plan;
                }

                $movs = $plan->movimientos()->get();
                Ruta::query()->whereIn('id', $movs->pluck('ruta_id'))->orderBy('id')->lockForUpdate()->get();

                $resultado = $this->validador->validar($plan);

                if (! $resultado['valido']) {
                    throw new ErrorRutas('plan_invalido', 'El plan ya no es válido; revalídelo.', 409, ['errores' => $resultado['errores']]);
                }

                $actor = User::query()->findOrFail($plan->ejecutado_por ?? $plan->autorizado_por);
                $motivo = "Rotación {$plan->folio}";
                $porRuta = $movs->keyBy('ruta_id');
                $procesados = 0;

                foreach ($resultado['orden'] as $fila) {
                    $ruta = Ruta::query()->where('uuid', $fila['ruta_uuid'])->firstOrFail();
                    /** @var MovimientoPlanRotacion $mov */
                    $mov = $porRuta->get($ruta->id);
                    $entrante = $mov->gestor_entrante_id === null ? null : User::query()->findOrFail($mov->gestor_entrante_id);

                    $this->rutas->asignarGestor($ruta, RolAsignacionRuta::Titular, $entrante, $actor, $motivo, $plan->fecha_efectiva, $plan->id);
                    $mov->orden = $fila['orden'];
                    $mov->ejecutado_en = CarbonImmutable::now();
                    $mov->save();
                    $this->publicarProgreso($plan, ++$procesados);
                }

                // Cadenas y ciclos: la exclusividad se verifica aquí (y no al COMMIT de una transacción externa).
                DB::statement('SET CONSTRAINTS rutas_titular_una_ruta IMMEDIATE');

                $plan->estado = EstadoPlanRotacion::Ejecutado;
                $plan->procesados = $procesados;
                $plan->ejecutado_en = CarbonImmutable::now();
                $plan->resultado_validacion = $resultado;
                $plan->save();

                $this->auditoria->registrar('rutas.rotacion.ejecutada', $plan, null, ['movimientos' => $procesados]);
                $this->outbox->registrar(self::EVENTO_EJECUTADA, 'plan_rotacion_ruta', $plan->id, [
                    'version' => 1,
                    'plan_uuid' => $plan->uuid,
                    'folio' => $plan->folio,
                    'fecha_efectiva' => $plan->fecha_efectiva->toIso8601String(),
                    'cartera_sigue_a' => 'ruta',
                    'movimientos' => array_map(fn (array $f) => [
                        'orden' => $f['orden'],
                        'ruta_uuid' => $f['ruta_uuid'],
                        'ruta_clave' => $f['ruta_clave'],
                        'gestor_saliente_uuid' => $f['saliente_uuid'],
                        'gestor_entrante_uuid' => $f['entrante_uuid'],
                    ], $resultado['orden']),
                    'ciclos' => $resultado['ciclos'],
                ]);

                return $plan;
            });
        } catch (Throwable $e) {
            $mensaje = $e instanceof ErrorRutas ? $e->getMessage() : 'Error al ejecutar la rotación: '.mb_substr($e->getMessage(), 0, 400);
            DB::transaction(function () use ($planId, $mensaje): void {
                /** @var PlanRotacionRuta $plan */
                $plan = PlanRotacionRuta::query()->whereKey($planId)->lockForUpdate()->firstOrFail();

                if ($plan->estado === EstadoPlanRotacion::Ejecutando) {
                    $plan->estado = EstadoPlanRotacion::Fallido;
                    $plan->error = $mensaje;
                    $plan->procesados = 0;
                    $plan->save();
                    $this->auditoria->registrar('rutas.rotacion.fallida', $plan, null, null, ['error' => $mensaje]);
                }

                $this->olvidarProgreso($plan);
            });

            throw $e instanceof ErrorRutas ? $e : new ErrorRutas('rotacion_fallida', $mensaje, 409);
        }
    }

    /**
     * @return array{estado: string, procesados: int, total: int, porcentaje: int, error: string|null}
     */
    public function progreso(PlanRotacionRuta $plan): array
    {
        $procesados = $plan->procesados;

        if ($plan->estado === EstadoPlanRotacion::Ejecutando) {
            $procesados = (int) $this->cache()->get($this->llaveProgreso($plan), 0);
        } elseif ($plan->estado === EstadoPlanRotacion::Ejecutado) {
            $procesados = $plan->total;
        }

        return [
            'estado' => $plan->estado->value,
            'procesados' => $procesados,
            'total' => $plan->total,
            'porcentaje' => $plan->total === 0 ? 0 : intdiv($procesados * 100, $plan->total),
            'error' => $plan->error,
        ];
    }

    /**
     * Historial de rutas de un colaborador (perfil): titular, suplente o volante, con fechas.
     *
     * @return list<array{ruta_uuid: string, ruta_clave: string, ruta_nombre: string, rol: string, vigente_desde: string, vigente_hasta: string|null, cobertura_uuid: string|null, plan_rotacion_folio: string|null, motivo: string|null}>
     */
    public function historialRutasDeColaborador(int $usuarioId): array
    {
        return array_values(array_map(fn ($f) => [
            'ruta_uuid' => (string) $f->ruta_uuid,
            'ruta_clave' => (string) $f->clave,
            'ruta_nombre' => (string) $f->nombre,
            'rol' => (string) $f->rol,
            'vigente_desde' => CarbonImmutable::parse($f->vigente_desde)->toIso8601String(),
            'vigente_hasta' => $f->vigente_hasta === null ? null : CarbonImmutable::parse($f->vigente_hasta)->toIso8601String(),
            'cobertura_uuid' => $f->cobertura_uuid === null ? null : (string) $f->cobertura_uuid,
            'plan_rotacion_folio' => $f->folio === null ? null : (string) $f->folio,
            'motivo' => $f->motivo === null ? null : (string) $f->motivo,
        ], DB::select(
            'SELECT r.uuid AS ruta_uuid, r.clave, r.nombre, h.rol, h.vigente_desde, h.vigente_hasta, h.motivo, c.uuid AS cobertura_uuid, p.folio
               FROM historial_asignaciones_ruta h
               JOIN rutas r ON r.id = h.ruta_id
          LEFT JOIN coberturas_ruta c ON c.id = h.cobertura_id
          LEFT JOIN planes_rotacion_ruta p ON p.id = h.plan_rotacion_id
              WHERE h.empresa_id = ? AND h.usuario_id = ? AND (h.vigente_hasta IS NULL OR h.vigente_hasta > h.vigente_desde)
           ORDER BY h.vigente_desde, h.id',
            [app(ContextoEmpresa::class)->idRequerido(), $usuarioId]
        )));
    }

    /**
     * @param  list<array{ruta_id: int, gestor_entrante_id: int|null}>  $movimientos
     */
    private function guardarMovimientos(PlanRotacionRuta $plan, array $movimientos): void
    {
        if ($movimientos === []) {
            throw new ErrorRutas('plan_vacio', 'El plan debe tener al menos un movimiento.');
        }

        $vistos = [];

        foreach ($movimientos as $m) {
            if (isset($vistos[$m['ruta_id']])) {
                throw new ErrorRutas('ruta_repetida', 'Una ruta aparece más de una vez en el plan.');
            }

            $vistos[$m['ruta_id']] = true;
            $ruta = Ruta::query()->whereKey($m['ruta_id'])->firstOrFail();

            if ($ruta->gestor_titular_id === $m['gestor_entrante_id']) {
                throw new ErrorRutas('movimiento_sin_cambio', "El gestor entrante ya es titular de la ruta {$ruta->clave}.");
            }

            MovimientoPlanRotacion::query()->create([
                'plan_id' => $plan->id,
                'ruta_id' => $ruta->id,
                'gestor_saliente_id' => $ruta->gestor_titular_id,
                'gestor_entrante_id' => $m['gestor_entrante_id'],
            ]);
        }
    }

    private function bloquear(PlanRotacionRuta $plan): PlanRotacionRuta
    {
        /** @var PlanRotacionRuta $bloqueado */
        $bloqueado = PlanRotacionRuta::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();

        return $bloqueado;
    }

    /**
     * @param  list<EstadoPlanRotacion>  $estados
     */
    private function exigir(PlanRotacionRuta $plan, array $estados): void
    {
        if (! in_array($plan->estado, $estados, true)) {
            throw new ErrorRutas('estado_invalido', "Operación no permitida con el plan en estado {$plan->estado->value}.", 409);
        }
    }

    private function cache(): Repository
    {
        return Cache::store(config('cache.default') === 'database' ? 'file' : null);
    }

    private function llaveProgreso(PlanRotacionRuta $plan): string
    {
        return "empresas:{$plan->empresa_id}:rutas:rotacion:{$plan->uuid}:procesados";
    }

    private function publicarProgreso(PlanRotacionRuta $plan, int $procesados): void
    {
        $this->cache()->put($this->llaveProgreso($plan), $procesados, now()->addDay());
    }

    private function olvidarProgreso(PlanRotacionRuta $plan): void
    {
        $this->cache()->forget($this->llaveProgreso($plan));
    }
}
