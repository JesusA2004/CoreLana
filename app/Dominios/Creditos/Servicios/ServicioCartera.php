<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\CriterioTraspaso;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstadoTraspaso;
use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\AsignacionCartera;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\TraspasoCartera;
use App\Dominios\Creditos\Trabajos\EjecutarTraspasoCartera;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cartera: quién es responsable de cada crédito (asignaciones_cartera) y traspasos masivos.
 *
 *  - Un único titular vigente por crédito (índice parcial). volante_temporal = cobertura de un gestor
 *    volante (Rutas: coberturas_ruta); promotor/coordinador = KPI de colocación.
 *  - Traspaso: borrador → validado (se congela la lista en detalle_traspaso_cartera) → autorizado
 *    (otra persona, permiso creditos.traspaso.autorizar) → ejecutando (job en cola «operaciones», lotes
 *    de N créditos, una transacción por lote, créditos bloqueados por id ascendente) → ejecutado.
 *  - Baja de colaborador (personas.colaborador_dado_de_baja): su cartera queda «pendiente de traspaso».
 *  - Rotación de rutas (rutas.rotacion_ejecutada, cartera_sigue_a = ruta): el titular de los créditos
 *    de cada ruta pasa al gestor entrante.
 */
final class ServicioCartera
{
    public const TAMANO_LOTE = 200;

    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    // ------------------------------------------------------------------ asignaciones

    public function asignarInicial(Credito $credito, ?int $titularId, ?int $usuarioId): void
    {
        $ahora = Carbon::now();
        if ($titularId !== null) {
            $this->crearAsignacion($credito, $titularId, RolAsignacionCartera::Titular, $credito->ruta_id, 'Alta del crédito', null, $usuarioId, $ahora);
        }
        $this->crearAsignacion($credito, $credito->promotor_usuario_id, RolAsignacionCartera::Promotor, null, 'Promotor de originación', null, $usuarioId, $ahora);
        if ($credito->coordinador_usuario_id !== null) {
            $this->crearAsignacion($credito, $credito->coordinador_usuario_id, RolAsignacionCartera::Coordinador, null, 'Coordinador de originación', null, $usuarioId, $ahora);
        }
    }

    /** Cierra titular y volantes vigentes (los roles de colocación se conservan para KPI). */
    public function cerrarAsignaciones(Credito $credito, string $motivo): void
    {
        AsignacionCartera::query()->where('credito_id', $credito->id)->whereNull('vigente_hasta')
            ->whereIn('rol', [RolAsignacionCartera::Titular->value, RolAsignacionCartera::VolanteTemporal->value])
            ->update(['vigente_hasta' => Carbon::now(), 'updated_at' => Carbon::now()]);
        unset($motivo);
    }

    public function titularVigente(int $creditoId): ?AsignacionCartera
    {
        /** @var AsignacionCartera|null $a */
        $a = AsignacionCartera::query()->where('credito_id', $creditoId)->where('rol', RolAsignacionCartera::Titular->value)->whereNull('vigente_hasta')->first();

        return $a;
    }

    /**
     * Cambia el titular (requiere el crédito bloqueado por el llamador). Devuelve [origen, destino];
     * null si el destino ya era el titular (idempotente).
     *
     * @return array{0: AsignacionCartera|null, 1: AsignacionCartera}|null
     */
    public function reasignarTitular(Credito $credito, int $destinoUsuarioId, ?int $destinoRutaId, string $motivo, ?int $traspasoId, ?int $usuarioId): ?array
    {
        $actual = $this->titularVigente($credito->id);
        if ($actual !== null && $actual->usuario_id === $destinoUsuarioId && $actual->ruta_id === ($destinoRutaId ?? $actual->ruta_id)) {
            return null;
        }
        $ahora = Carbon::now();
        $actual?->forceFill(['vigente_hasta' => $ahora])->save();
        $nueva = $this->crearAsignacion($credito, $destinoUsuarioId, RolAsignacionCartera::Titular, $destinoRutaId ?? ($actual !== null ? $actual->ruta_id : null) ?? $credito->ruta_id, $motivo, $traspasoId, $usuarioId, $ahora);
        if ($destinoRutaId !== null && $destinoRutaId !== $credito->ruta_id) {
            $credito->forceFill(['ruta_id' => $destinoRutaId])->save();
        }

        return [$actual, $nueva];
    }

    private function crearAsignacion(Credito $credito, int $usuarioId, RolAsignacionCartera $rol, ?int $rutaId, string $motivo, ?int $traspasoId, ?int $asignadoPor, Carbon $desde): AsignacionCartera
    {
        /** @var AsignacionCartera $a */
        $a = AsignacionCartera::query()->create([
            'credito_id' => $credito->id,
            'usuario_id' => $usuarioId,
            'ruta_id' => $rutaId,
            'rol' => $rol,
            'vigente_desde' => $desde,
            'motivo' => mb_substr($motivo, 0, 500),
            'traspaso_id' => $traspasoId,
            'asignado_por' => $asignadoPor,
        ]);

        return $a;
    }

    // ------------------------------------------------------------------ traspasos

    /**
     * @param  array{origen_usuario_id?: int|null, origen_ruta_id?: int|null, destino_usuario_id: int, destino_ruta_id?: int|null, sucursal_id?: int|null, criterio: string, filtro?: array<string, mixed>|null, seleccion?: list<int>|null, tipo_motivo?: string, motivo: string}  $datos  seleccion = ids internos de crédito
     */
    public function crearTraspaso(array $datos, User $creador): TraspasoCartera
    {
        $criterio = CriterioTraspaso::from($datos['criterio']);
        if ($criterio === CriterioTraspaso::Todos && ($datos['origen_usuario_id'] ?? null) === null && ($datos['origen_ruta_id'] ?? null) === null) {
            throw new ErrorCredito('traspaso_invalido', 'El criterio «todos» requiere gestor o ruta de origen.', [], 422);
        }
        $ambito = new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $datos['sucursal_id'] ?? null);
        $this->autorizador->verificar($creador, 'creditos.traspaso.crear', $ambito);

        return DB::transaction(function () use ($datos, $criterio, $creador): TraspasoCartera {
            /** @var TraspasoCartera $t */
            $t = TraspasoCartera::query()->create([
                'folio' => $this->folios->siguiente('traspaso_cartera', '', 'TRC-', 8),
                'origen_usuario_id' => $datos['origen_usuario_id'] ?? null,
                'origen_ruta_id' => $datos['origen_ruta_id'] ?? null,
                'destino_usuario_id' => $datos['destino_usuario_id'],
                'destino_ruta_id' => $datos['destino_ruta_id'] ?? null,
                'sucursal_id' => $datos['sucursal_id'] ?? null,
                'criterio' => $criterio,
                'filtro' => $criterio === CriterioTraspaso::Filtro ? ($datos['filtro'] ?? []) : null,
                'seleccion' => $criterio === CriterioTraspaso::Seleccion ? array_values(array_unique(array_map('intval', $datos['seleccion'] ?? []))) : null,
                'tipo_motivo' => $datos['tipo_motivo'] ?? 'operativo',
                'motivo' => mb_substr($datos['motivo'], 0, 500),
                'estado' => EstadoTraspaso::Borrador,
                'creado_por' => $creador->id,
            ]);
            $this->auditoria->registrar('creditos.traspaso.creado', $t, null, ['folio' => $t->folio, 'criterio' => $criterio->value]);

            return $t;
        });
    }

    /** Congela la lista de créditos del traspaso (se puede revalidar mientras no esté autorizado). */
    public function validar(TraspasoCartera $traspaso, User $usuario): TraspasoCartera
    {
        $this->autorizador->verificar($usuario, 'creditos.traspaso.crear', $this->ambito($traspaso));

        return DB::transaction(function () use ($traspaso): TraspasoCartera {
            /** @var TraspasoCartera $t */
            $t = TraspasoCartera::query()->whereKey($traspaso->id)->lockForUpdate()->firstOrFail();
            $this->transicion($t, EstadoTraspaso::Validado);
            DB::table('detalle_traspaso_cartera')->where('traspaso_id', $t->id)->delete();

            $consulta = $this->consultaCreditos($t)->select('creditos.id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('detalle_traspaso_cartera as d')->whereColumn('d.credito_id', 'creditos.id')->where('d.estado', 'pendiente'));
            $sql = $consulta->toBase();
            $bind = $sql->getBindings();
            $titular = "(SELECT a.id FROM asignaciones_cartera a WHERE a.credito_id = c.id AND a.rol = 'titular' AND a.vigente_hasta IS NULL)";
            $titularUsuario = "(SELECT a.usuario_id FROM asignaciones_cartera a WHERE a.credito_id = c.id AND a.rol = 'titular' AND a.vigente_hasta IS NULL)";
            DB::insert(
                "INSERT INTO detalle_traspaso_cartera (empresa_id, traspaso_id, credito_id, asignacion_origen_id, titular_origen_id, estado)
                 SELECT c.empresa_id, ?, c.id, {$titular}, {$titularUsuario}, 'pendiente'
                   FROM creditos c WHERE c.id IN ({$sql->toSql()})",
                array_merge([$t->id], $bind)
            );
            $total = (int) DB::table('detalle_traspaso_cartera')->where('traspaso_id', $t->id)->count();
            if ($total === 0) {
                throw new ErrorCredito('traspaso_vacio', 'Ningún crédito cumple el criterio del traspaso.', [], 422);
            }
            $t->forceFill(['total_creditos' => $total, 'procesados' => 0, 'omitidos' => 0, 'validado_en' => Carbon::now()])->save();
            $this->auditoria->registrar('creditos.traspaso.validado', $t, null, ['total_creditos' => $total]);

            return $t;
        });
    }

    public function autorizar(TraspasoCartera $traspaso, User $autorizador): TraspasoCartera
    {
        $this->autorizador->verificarAprobacion($autorizador, $traspaso->creado_por, 'creditos.traspaso.autorizar', $this->ambito($traspaso));

        return DB::transaction(function () use ($traspaso, $autorizador): TraspasoCartera {
            /** @var TraspasoCartera $t */
            $t = TraspasoCartera::query()->whereKey($traspaso->id)->lockForUpdate()->firstOrFail();
            $this->transicion($t, EstadoTraspaso::Autorizado);
            $t->forceFill(['autorizado_por' => $autorizador->id, 'autorizado_en' => Carbon::now()])->save();
            $this->auditoria->registrar('creditos.traspaso.autorizado', $t, null, ['autorizado_por' => $autorizador->id]);

            return $t;
        });
    }

    public function ejecutar(TraspasoCartera $traspaso, User $usuario): TraspasoCartera
    {
        $this->autorizador->verificar($usuario, 'creditos.traspaso.ejecutar', $this->ambito($traspaso));

        $t = DB::transaction(function () use ($traspaso): TraspasoCartera {
            /** @var TraspasoCartera $t */
            $t = TraspasoCartera::query()->whereKey($traspaso->id)->lockForUpdate()->firstOrFail();
            if ($t->estado === EstadoTraspaso::Ejecutando || $t->estado === EstadoTraspaso::Ejecutado) {
                return $t;
            }
            $this->transicion($t, EstadoTraspaso::Ejecutando);
            $t->forceFill(['iniciado_en' => $t->iniciado_en ?? Carbon::now(), 'error' => null])->save();
            $this->auditoria->registrar('creditos.traspaso.ejecucion_iniciada', $t);
            EjecutarTraspasoCartera::dispatch($t->empresa_id, $t->id);

            return $t;
        });

        return $t->refresh();
    }

    public function cancelar(TraspasoCartera $traspaso, User $usuario): TraspasoCartera
    {
        $this->autorizador->verificar($usuario, 'creditos.traspaso.crear', $this->ambito($traspaso));

        return DB::transaction(function () use ($traspaso): TraspasoCartera {
            /** @var TraspasoCartera $t */
            $t = TraspasoCartera::query()->whereKey($traspaso->id)->lockForUpdate()->firstOrFail();
            $this->transicion($t, EstadoTraspaso::Cancelado);
            DB::table('detalle_traspaso_cartera')->where('traspaso_id', $t->id)->where('estado', 'pendiente')->delete();
            $this->auditoria->registrar('creditos.traspaso.cancelado', $t);

            return $t;
        });
    }

    /**
     * Procesa un lote (una transacción). Devuelve los detalles pendientes restantes.
     * Orden de bloqueo: traspaso → créditos por id ascendente → asignaciones.
     */
    public function procesarLote(int $traspasoId, int $tamano = self::TAMANO_LOTE): int
    {
        return DB::transaction(function () use ($traspasoId, $tamano): int {
            /** @var TraspasoCartera $t */
            $t = TraspasoCartera::query()->whereKey($traspasoId)->lockForUpdate()->firstOrFail();
            if ($t->estado !== EstadoTraspaso::Ejecutando) {
                return 0;
            }
            $detalles = DB::table('detalle_traspaso_cartera')->where('traspaso_id', $t->id)->where('estado', 'pendiente')
                ->orderBy('credito_id')->limit($tamano)->get();
            $creditos = Credito::query()->whereIn('id', $detalles->pluck('credito_id')->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $procesados = 0;
            $omitidos = 0;
            $ahora = Carbon::now();
            foreach ($detalles as $det) {
                /** @var Credito|null $credito */
                $credito = $creditos[$det->credito_id] ?? null;
                $omision = match (true) {
                    $credito === null => 'credito_inexistente',
                    ! in_array($credito->estado, [EstadoCredito::PendienteDesembolso, EstadoCredito::Vigente, EstadoCredito::Vencido], true) => 'credito_'.$credito->estado->value,
                    default => null,
                };
                if ($omision === null) {
                    $cambio = $this->reasignarTitular($credito, $t->destino_usuario_id, $t->destino_ruta_id, 'Traspaso '.$t->folio.': '.$t->motivo, $t->id, $t->autorizado_por);
                    if ($cambio === null) {
                        $omision = 'ya_asignado_al_destino';
                    } else {
                        DB::table('detalle_traspaso_cartera')->where('id', $det->id)->update(['estado' => 'procesado', 'asignacion_destino_id' => $cambio[1]->id, 'procesado_en' => $ahora]);
                        $procesados++;

                        continue;
                    }
                }
                DB::table('detalle_traspaso_cartera')->where('id', $det->id)->update(['estado' => 'omitido', 'motivo_omision' => $omision, 'procesado_en' => $ahora]);
                $omitidos++;
            }
            $t->forceFill(['procesados' => $t->procesados + $procesados, 'omitidos' => $t->omitidos + $omitidos])->save();

            $restantes = (int) DB::table('detalle_traspaso_cartera')->where('traspaso_id', $t->id)->where('estado', 'pendiente')->count();
            if ($restantes === 0) {
                $this->transicion($t, EstadoTraspaso::Ejecutado);
                $t->forceFill(['ejecutado_en' => $ahora])->save();
                $this->auditoria->registrar('creditos.traspaso.ejecutado', $t, null, ['procesados' => $t->procesados, 'omitidos' => $t->omitidos]);
                $this->outbox->registrar('creditos.cartera_traspasada', 'traspaso_cartera', $t->id, [
                    'traspaso_uuid' => $t->uuid,
                    'folio' => $t->folio,
                    'tipo_motivo' => $t->tipo_motivo,
                    'origen_usuario_id' => $t->origen_usuario_id,
                    'destino_usuario_id' => $t->destino_usuario_id,
                    'destino_ruta_id' => $t->destino_ruta_id,
                    'procesados' => $t->procesados,
                    'omitidos' => $t->omitidos,
                ]);
            }

            return $restantes;
        });
    }

    public function marcarFallido(int $traspasoId, string $error): void
    {
        DB::transaction(function () use ($traspasoId, $error): void {
            /** @var TraspasoCartera|null $t */
            $t = TraspasoCartera::query()->whereKey($traspasoId)->lockForUpdate()->first();
            if ($t === null || $t->estado !== EstadoTraspaso::Ejecutando) {
                return;
            }
            $this->transicion($t, EstadoTraspaso::Fallido);
            $t->forceFill(['error' => mb_substr($error, 0, 1000)])->save();
        });
    }

    /**
     * Créditos que abarca un traspaso según su criterio (activos de la empresa en contexto).
     *
     * @return Builder<Credito>
     */
    public function consultaCreditos(TraspasoCartera $t): Builder
    {
        $q = Credito::query()->whereIn('creditos.estado', ['pendiente_desembolso', 'vigente', 'vencido']);
        if ($t->sucursal_id !== null) {
            $q->where('creditos.sucursal_id', $t->sucursal_id);
        }
        if ($t->origen_usuario_id !== null) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('asignaciones_cartera as a')->whereColumn('a.credito_id', 'creditos.id')
                ->where('a.rol', 'titular')->whereNull('a.vigente_hasta')->where('a.usuario_id', $t->origen_usuario_id));
        }
        if ($t->origen_ruta_id !== null) {
            $q->where('creditos.ruta_id', $t->origen_ruta_id);
        }
        if ($t->criterio === CriterioTraspaso::Seleccion) {
            $q->whereIn('creditos.id', $t->seleccion ?? []);
        }
        if ($t->criterio === CriterioTraspaso::Filtro) {
            $this->aplicarFiltro($q, $t->filtro ?? []);
        }

        return $q;
    }

    /**
     * Filtros comunes (traspasos y listados): nombre (trigram sobre personas.nombre_completo_busqueda),
     * numero_contrato (exacto o prefijo con «*»), estado(s), días de atraso min/max, sucursal, ruta.
     *
     * @param  Builder<Credito>  $q
     * @param  array<string, mixed>  $f
     */
    public function aplicarFiltro(Builder $q, array $f): void
    {
        if (isset($f['nombre']) && is_string($f['nombre']) && trim($f['nombre']) !== '') {
            $nombre = HasherPii::nombreBusqueda($f['nombre']);
            $q->whereIn('creditos.persona_id', fn ($s) => $s->select('id')->from('personas')
                ->where(fn ($w) => $w->whereRaw('nombre_completo_busqueda % ?', [$nombre])->orWhere('nombre_completo_busqueda', 'like', '%'.addcslashes($nombre, '%_\\').'%')));
        }
        if (isset($f['numero_contrato']) && is_string($f['numero_contrato']) && $f['numero_contrato'] !== '') {
            $numero = strtoupper($f['numero_contrato']);
            str_ends_with($numero, '*')
                ? $q->where('creditos.numero_contrato', 'like', addcslashes(rtrim($numero, '*'), '%_\\').'%')
                : $q->where('creditos.numero_contrato', $numero);
        }
        if (isset($f['estado'])) {
            $q->whereIn('creditos.estado', array_values(array_map('strval', (array) $f['estado'])));
        }
        if (isset($f['sucursal_id'])) {
            $q->where('creditos.sucursal_id', (int) $f['sucursal_id']);
        }
        if (isset($f['ruta_id'])) {
            $q->where('creditos.ruta_id', (int) $f['ruta_id']);
        }
        if (isset($f['dias_atraso_min']) || isset($f['dias_atraso_max']) || isset($f['tramo'])) {
            $q->whereIn('creditos.id', function ($s) use ($f) {
                $s->select('credito_id')->from('saldos_credito');
                if (isset($f['dias_atraso_min'])) {
                    $s->where('dias_atraso', '>=', (int) $f['dias_atraso_min']);
                }
                if (isset($f['dias_atraso_max'])) {
                    $s->where('dias_atraso', '<=', (int) $f['dias_atraso_max']);
                }
                if (isset($f['tramo'])) {
                    $s->where('tramo_mora', (string) $f['tramo']);
                }
            });
        }
    }

    // ------------------------------------------------------------------ eventos de otros dominios

    /** Baja de colaborador: su cartera (titular y volante) queda pendiente de traspaso. */
    /**
     * Créditos que el usuario aún tiene asignados como titular o volante temporal (cartera por traspasar).
     * Lo usa Seguridad para exigir el traspaso antes de dar de baja a un colaborador.
     */
    public function creditosAsignadosA(int $usuarioId): int
    {
        return AsignacionCartera::query()->where('usuario_id', $usuarioId)->whereNull('vigente_hasta')
            ->whereIn('rol', [RolAsignacionCartera::Titular->value, RolAsignacionCartera::VolanteTemporal->value])
            ->distinct()->count('credito_id');
    }

    public function marcarPendientePorBaja(int $usuarioId, string $motivo): int
    {
        return DB::transaction(function () use ($usuarioId, $motivo): int {
            $n = AsignacionCartera::query()->where('usuario_id', $usuarioId)->whereNull('vigente_hasta')->whereNull('pendiente_traspaso_desde')
                ->whereIn('rol', [RolAsignacionCartera::Titular->value, RolAsignacionCartera::VolanteTemporal->value])
                ->update(['pendiente_traspaso_desde' => Carbon::now(), 'motivo_pendiente' => mb_substr($motivo, 0, 200), 'updated_at' => Carbon::now()]);
            if ($n > 0) {
                $this->auditoria->registrar('creditos.cartera.pendiente_traspaso', null, null, ['usuario_id' => $usuarioId, 'asignaciones' => $n], ['motivo' => $motivo]);
                $this->outbox->registrar('creditos.cartera_pendiente_traspaso', 'usuario', $usuarioId, ['usuario_id' => $usuarioId, 'asignaciones' => $n, 'motivo' => $motivo]);
            }

            return $n;
        });
    }

    /**
     * Rotación de rutas: por cada movimiento {ruta_uuid, gestor_entrante_uuid}, el titular de los
     * créditos activos de la ruta pasa al gestor entrante. Una transacción por movimiento; créditos
     * bloqueados por id ascendente; idempotente (si ya es el titular, se omite).
     *
     * @param  list<array<string, mixed>>  $movimientos
     * @return int créditos reasignados
     */
    public function aplicarRotacion(string $planUuid, array $movimientos, ?string $folio = null): int
    {
        $total = 0;
        usort($movimientos, fn ($a, $b) => ((int) ($a['orden'] ?? 0)) <=> ((int) ($b['orden'] ?? 0)));
        foreach ($movimientos as $m) {
            $rutaId = DB::table('rutas')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', (string) ($m['ruta_uuid'] ?? ''))->value('id');
            $entrante = DB::table('users')->where('uuid', (string) ($m['gestor_entrante_uuid'] ?? ''))->value('id');
            if ($rutaId === null || $entrante === null) {
                continue;
            }
            $total += DB::transaction(function () use ($rutaId, $entrante, $planUuid, $folio): int {
                $n = 0;
                $creditos = Credito::query()->where('ruta_id', (int) $rutaId)->whereIn('estado', ['pendiente_desembolso', 'vigente', 'vencido'])
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($creditos as $credito) {
                    if ($this->reasignarTitular($credito, (int) $entrante, (int) $rutaId, 'Rotación de ruta '.($folio ?? $planUuid), null, null) !== null) {
                        $n++;
                    }
                }

                return $n;
            });
        }
        if ($total > 0) {
            DB::transaction(fn () => $this->auditoria->registrar('creditos.cartera.rotacion_aplicada', null, null, ['plan_uuid' => $planUuid, 'creditos' => $total]));
        }

        return $total;
    }

    private function transicion(TraspasoCartera $t, EstadoTraspaso $destino): void
    {
        if (! $t->estado->puedePasarA($destino)) {
            throw new ErrorCredito('transicion_traspaso_invalida', "El traspaso no puede pasar de {$t->estado->value} a {$destino->value}.", [], 409);
        }
        $t->estado = $destino;
    }

    private function ambito(TraspasoCartera $t): AmbitoOperacion
    {
        return new AmbitoOperacion($t->empresa_id, sucursalId: $t->sucursal_id);
    }
}
