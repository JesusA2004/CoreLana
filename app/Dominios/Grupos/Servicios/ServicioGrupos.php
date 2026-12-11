<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Servicios;

use App\Dominios\Grupos\Datos\ConteoSexo;
use App\Dominios\Grupos\Datos\ResultadoElegibilidadGrupo;
use App\Dominios\Grupos\Enums\CargoIntegrante;
use App\Dominios\Grupos\Enums\EstadoCiclo;
use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Excepciones\ErrorGrupos;
use App\Dominios\Grupos\Modelos\CicloGrupo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Modelos\HistorialEstadoGrupo;
use App\Dominios\Grupos\Modelos\IntegranteGrupo;
use App\Dominios\Grupos\Modelos\ParticipacionCiclo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Enums\EstadoPersona;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CONTRATO PÚBLICO de grupos solidarios (Originación, Créditos, Reportes):
 *
 *   $r = app(ServicioGrupos::class)->validarElegibilidad($grupo);        // antes de solicitar crédito
 *   $c = app(ServicioGrupos::class)->conteoPorSexo($grupo);              // H/M de reportes Lendus
 *   app(ServicioGrupos::class)->asociarCreditos($ciclo, $creditoGrupalId, [$integranteId => $creditoId]);
 *
 * Toda escritura bloquea la fila del grupo (FOR UPDATE) para serializar altas/bajas/ciclos y respetar
 * mínimo/máximo; invariantes reforzados por índices únicos parciales en PostgreSQL. Auditoría + outbox
 * (`grupos.*`) en la misma transacción.
 */
final class ServicioGrupos
{
    public const ATRIBUTOS_EDITABLES = [
        'nombre', 'nodo_id', 'producto_crediticio_id', 'promotor_usuario_id', 'coordinador_usuario_id', 'dia_reunion',
        'hora_reunion', 'lugar_reunion', 'domicilio_reunion_id', 'garantia_solidaria', 'garantia_cruzada',
    ];

    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly ResolutorLimitesIntegrantes $limites,
        private readonly VerificadorBloqueos $bloqueos,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  nombre, sucursal_id, fecha_formacion? + ATRIBUTOS_EDITABLES; latitud/longitud opcionales (cadenas)
     */
    public function formar(array $datos, ?int $usuarioId = null): GrupoSolidario
    {
        return DB::transaction(function () use ($datos, $usuarioId) {
            $sucursal = Sucursal::query()->where('id', $datos['sucursal_id'] ?? 0)->first()
                ?? throw new ErrorGrupos('sucursal_no_encontrada', 'Sucursal no encontrada.', null, 404);
            $this->validarNodo($datos['nodo_id'] ?? null, $sucursal->id);

            $grupo = new GrupoSolidario(array_intersect_key($datos, array_flip(self::ATRIBUTOS_EDITABLES)) + [
                'sucursal_id' => $sucursal->id,
                'fecha_formacion' => $datos['fecha_formacion'] ?? CarbonImmutable::today()->toDateString(),
                'estado' => EstadoGrupo::Formacion,
                'ciclo_actual' => 0,
                'creado_por' => $usuarioId,
            ]);
            $grupo->setAttribute('clave', $this->folios->siguiente('grupo_solidario', '', 'GS-', 6));
            $grupo->save();
            $this->fijarUbicacion($grupo, $datos['latitud'] ?? null, $datos['longitud'] ?? null);
            $this->historial($grupo, null, EstadoGrupo::Formacion, 'Formación del grupo', $usuarioId);

            $this->auditoria->registrar('grupos.grupo.formar', $grupo, null, ['clave' => $grupo->clave, 'nombre' => $grupo->nombre, 'sucursal_id' => $grupo->sucursal_id]);
            $this->outbox->registrar('grupos.grupo_formado', 'grupo_solidario', $grupo->id, ['grupo_uuid' => $grupo->uuid, 'clave' => $grupo->clave]);

            return $grupo->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $datos  ATRIBUTOS_EDITABLES; latitud/longitud opcionales
     */
    public function actualizar(GrupoSolidario $grupo, array $datos): GrupoSolidario
    {
        return DB::transaction(function () use ($grupo, $datos) {
            $fila = $this->bloquear($grupo);
            if ($fila->estado === EstadoGrupo::Disuelto) {
                throw new ErrorGrupos('grupo_disuelto', 'Un grupo disuelto no se modifica.', null, 409);
            }
            if (array_key_exists('nodo_id', $datos)) {
                $this->validarNodo($datos['nodo_id'], $fila->sucursal_id);
            }
            $cambios = array_intersect_key($datos, array_flip(self::ATRIBUTOS_EDITABLES));
            $antes = $fila->only(array_keys($cambios));
            $fila->fill($cambios)->save();
            if (array_key_exists('latitud', $datos) || array_key_exists('longitud', $datos)) {
                $this->fijarUbicacion($fila, $datos['latitud'] ?? null, $datos['longitud'] ?? null);
            }

            $this->auditoria->registrar('grupos.grupo.editar', $fila, $antes, $fila->only(array_keys($cambios)));
            $this->outbox->registrar('grupos.grupo_actualizado', 'grupo_solidario', $fila->id, ['grupo_uuid' => $fila->uuid]);

            return $fila->refresh();
        });
    }

    public function agregarIntegrante(GrupoSolidario $grupo, Persona $persona, CargoIntegrante $cargo = CargoIntegrante::Integrante, ?string $fechaAlta = null, bool $garanteSolidario = true, ?int $usuarioId = null): IntegranteGrupo
    {
        return DB::transaction(function () use ($grupo, $persona, $cargo, $fechaAlta, $garanteSolidario, $usuarioId) {
            $fila = $this->bloquear($grupo);
            if (! $fila->estado->admiteAltas()) {
                throw new ErrorGrupos('grupo_no_admite_altas', "El grupo en estado {$fila->estado->value} no admite integrantes nuevas.", null, 409);
            }
            if ($this->cicloAbierto($fila) !== null) {
                throw new ErrorGrupos('ciclo_abierto', 'No se agregan integrantes con un ciclo abierto; ciérrelo primero.', null, 409);
            }
            if ($persona->estado !== EstadoPersona::Activa) {
                throw new ErrorGrupos('persona_inactiva', 'La persona no está activa.');
            }
            if (IntegranteGrupo::query()->where('grupo_solidario_id', $fila->id)->where('persona_id', $persona->id)->whereNull('fecha_baja')->exists()) {
                throw new ErrorGrupos('integrante_duplicada', 'La persona ya es integrante activa del grupo.', null, 409);
            }

            $limites = $this->limites->resolver($fila->producto_crediticio_id);
            $activas = $this->contarActivas($fila);
            if ($activas >= $limites->maximo) {
                throw new ErrorGrupos('integrantes_excedidos', "El grupo ya tiene el máximo de {$limites->maximo} integrantes.", ['maximo' => $limites->maximo], 409);
            }
            if (! $limites->permiteMultiplesGrupos) {
                $otro = IntegranteGrupo::query()
                    ->where('persona_id', $persona->id)->whereNull('fecha_baja')->where('grupo_solidario_id', '<>', $fila->id)
                    ->whereHas('grupo', fn ($q) => $q->where('estado', '<>', EstadoGrupo::Disuelto->value))
                    ->exists();
                if ($otro) {
                    throw new ErrorGrupos('persona_en_otro_grupo', 'La persona ya es integrante activa de otro grupo.', null, 409);
                }
            }
            $bloqueos = $this->bloqueos->verificar($persona->id, OperacionBloqueo::Originacion->value);
            if ($bloqueos !== []) {
                throw new ErrorGrupos('persona_bloqueada', 'La persona tiene bloqueos vigentes.', ['bloqueos' => array_map(fn ($b) => $b->aArreglo(), $bloqueos)]);
            }
            if ($cargo->esDirectivo()) {
                $this->exigirCargoLibre($fila, $cargo, null);
            }

            $fecha = $fechaAlta ?? CarbonImmutable::today()->toDateString();
            if (CarbonImmutable::parse($fecha)->lessThan($fila->fecha_formacion)) {
                throw new ErrorGrupos('fecha_invalida', 'La fecha de alta no puede ser anterior a la formación del grupo.');
            }

            $integrante = $this->insertarUnico(fn () => IntegranteGrupo::query()->create([
                'grupo_solidario_id' => $fila->id,
                'persona_id' => $persona->id,
                'cliente_id' => Cliente::query()->where('persona_id', $persona->id)->value('id'),
                'cargo' => $cargo,
                'fecha_alta' => $fecha,
                'ciclo_ingreso' => $fila->ciclo_actual + 1,
                'garante_solidario' => $garanteSolidario,
                'alta_por' => $usuarioId,
            ]));

            $this->auditoria->registrar('grupos.integrante.agregar', $integrante, null, ['grupo' => $fila->clave, 'persona_uuid' => $persona->uuid, 'cargo' => $cargo->value]);
            $this->outbox->registrar('grupos.integrante_agregado', 'grupo_solidario', $fila->id, [
                'grupo_uuid' => $fila->uuid, 'integrante_uuid' => $integrante->uuid, 'persona_uuid' => $persona->uuid, 'cargo' => $cargo->value,
            ]);

            return $integrante;
        });
    }

    public function quitarIntegrante(IntegranteGrupo $integrante, string $motivo, ?string $fechaBaja = null, ?int $usuarioId = null): IntegranteGrupo
    {
        return DB::transaction(function () use ($integrante, $motivo, $fechaBaja, $usuarioId) {
            $grupo = $this->bloquear($integrante->grupo);
            /** @var IntegranteGrupo $fila */
            $fila = IntegranteGrupo::query()->whereKey($integrante->id)->lockForUpdate()->firstOrFail();
            if (! $fila->activo()) {
                throw new ErrorGrupos('integrante_ya_dada_de_baja', 'La integrante ya fue dada de baja.', null, 409);
            }
            $fecha = $fechaBaja ?? CarbonImmutable::today()->toDateString();
            if (CarbonImmutable::parse($fecha)->lessThan($fila->fecha_alta)) {
                throw new ErrorGrupos('fecha_invalida', 'La fecha de baja no puede ser anterior al alta.');
            }

            $fila->fill([
                'fecha_baja' => $fecha,
                'motivo_baja' => mb_substr($motivo, 0, 300),
                'ciclo_baja' => $grupo->ciclo_actual,
                'baja_por' => $usuarioId,
            ])->save();

            $this->auditoria->registrar('grupos.integrante.quitar', $fila, ['activa' => true], ['activa' => false], ['motivo' => $motivo, 'grupo' => $grupo->clave]);
            $this->outbox->registrar('grupos.integrante_dada_de_baja', 'grupo_solidario', $grupo->id, [
                'grupo_uuid' => $grupo->uuid, 'integrante_uuid' => $fila->uuid, 'motivo' => $motivo,
            ]);

            return $fila;
        });
    }

    public function cambiarCargo(IntegranteGrupo $integrante, CargoIntegrante $cargo, ?int $usuarioId = null): IntegranteGrupo
    {
        return DB::transaction(function () use ($integrante, $cargo, $usuarioId) {
            $grupo = $this->bloquear($integrante->grupo);
            /** @var IntegranteGrupo $fila */
            $fila = IntegranteGrupo::query()->whereKey($integrante->id)->lockForUpdate()->firstOrFail();
            if (! $fila->activo()) {
                throw new ErrorGrupos('integrante_ya_dada_de_baja', 'La integrante está dada de baja.', null, 409);
            }
            if ($fila->cargo === $cargo) {
                return $fila;
            }
            if ($cargo->esDirectivo()) {
                $this->exigirCargoLibre($grupo, $cargo, $fila->id);
            }
            $antes = $fila->cargo->value;
            $fila->cargo = $cargo;
            $this->insertarUnico(fn () => $fila->save());

            $this->auditoria->registrar('grupos.integrante.cambiar_cargo', $fila, ['cargo' => $antes], ['cargo' => $cargo->value], ['usuario_id' => $usuarioId]);
            $this->outbox->registrar('grupos.cargo_cambiado', 'grupo_solidario', $grupo->id, [
                'grupo_uuid' => $grupo->uuid, 'integrante_uuid' => $fila->uuid, 'de' => $antes, 'a' => $cargo->value,
            ]);

            return $fila;
        });
    }

    /**
     * Activar exige el mínimo de integrantes y presidenta; disolver exige no tener ciclo abierto y da de
     * baja a las integrantes activas.
     */
    public function cambiarEstado(GrupoSolidario $grupo, EstadoGrupo $destino, string $motivo, ?int $usuarioId = null, ?string $fecha = null): GrupoSolidario
    {
        return DB::transaction(function () use ($grupo, $destino, $motivo, $usuarioId, $fecha) {
            $fila = $this->bloquear($grupo);
            $origen = $fila->estado;
            if (! $origen->puedeCambiarA($destino)) {
                throw new ErrorGrupos('transicion_invalida', "El grupo no puede pasar de {$origen->value} a {$destino->value}.", null, 409);
            }
            $fecha ??= CarbonImmutable::today()->toDateString();

            if ($destino === EstadoGrupo::Activo) {
                $limites = $this->limites->resolver($fila->producto_crediticio_id);
                $activas = $this->contarActivas($fila);
                if ($activas < $limites->minimo) {
                    throw new ErrorGrupos('integrantes_insuficientes', "El grupo requiere al menos {$limites->minimo} integrantes (tiene {$activas}).", ['minimo' => $limites->minimo, 'actuales' => $activas]);
                }
                if ($activas > $limites->maximo) {
                    throw new ErrorGrupos('integrantes_excedidos', "El grupo admite máximo {$limites->maximo} integrantes (tiene {$activas}).", ['maximo' => $limites->maximo, 'actuales' => $activas]);
                }
                if (! $this->tieneCargo($fila, CargoIntegrante::Presidenta)) {
                    throw new ErrorGrupos('sin_presidenta', 'El grupo requiere una presidenta para activarse.');
                }
            }
            if ($destino === EstadoGrupo::Disuelto) {
                if ($this->cicloAbierto($fila) !== null) {
                    throw new ErrorGrupos('ciclo_abierto', 'No se disuelve un grupo con un ciclo abierto.', null, 409);
                }
                IntegranteGrupo::query()->where('grupo_solidario_id', $fila->id)->whereNull('fecha_baja')->get()
                    ->each(fn (IntegranteGrupo $i) => $i->fill([
                        'fecha_baja' => max($fecha, $i->fecha_alta->toDateString()),
                        'motivo_baja' => 'Disolución del grupo',
                        'ciclo_baja' => $fila->ciclo_actual,
                        'baja_por' => $usuarioId,
                    ])->save());
                $fila->fecha_disolucion = CarbonImmutable::parse($fecha);
            }

            $fila->estado = $destino;
            $fila->save();
            $this->historial($fila, $origen, $destino, $motivo, $usuarioId);
            $this->auditoria->registrar('grupos.grupo.cambiar_estado', $fila, ['estado' => $origen->value], ['estado' => $destino->value], ['motivo' => $motivo]);
            $this->outbox->registrar('grupos.grupo_estado_cambiado', 'grupo_solidario', $fila->id, ['grupo_uuid' => $fila->uuid, 'de' => $origen->value, 'a' => $destino->value]);

            return $fila;
        });
    }

    /**
     * Inicia el siguiente ciclo: exige grupo elegible (validarElegibilidad) y toma la instantánea de las
     * integrantes activas como participaciones.
     *
     * @param  array<int, string>  $montos  integrante_grupo_id => monto solicitado (cadena decimal), opcional
     */
    public function iniciarCiclo(GrupoSolidario $grupo, ?string $fechaInicio = null, ?int $productoId = null, array $montos = [], ?int $usuarioId = null): CicloGrupo
    {
        return DB::transaction(function () use ($grupo, $fechaInicio, $productoId, $montos, $usuarioId) {
            $fila = $this->bloquear($grupo);
            $elegibilidad = $this->validarElegibilidad($fila);
            if (! $elegibilidad->elegible) {
                throw new ErrorGrupos('grupo_no_elegible', 'El grupo no es elegible para iniciar un ciclo.', $elegibilidad->aArreglo());
            }
            $fecha = $fechaInicio ?? CarbonImmutable::today()->toDateString();
            $ultimo = CicloGrupo::query()->where('grupo_solidario_id', $fila->id)->orderByDesc('numero')->first();
            if ($ultimo !== null && $ultimo->fecha_fin !== null && CarbonImmutable::parse($fecha)->lessThan($ultimo->fecha_fin)) {
                throw new ErrorGrupos('fecha_invalida', 'El ciclo no puede iniciar antes del cierre del ciclo anterior.');
            }

            $integrantes = IntegranteGrupo::query()->where('grupo_solidario_id', $fila->id)->whereNull('fecha_baja')->orderBy('id')->get();
            $numero = $fila->ciclo_actual + 1;
            $ciclo = $this->insertarUnico(fn () => CicloGrupo::query()->create([
                'grupo_solidario_id' => $fila->id,
                'numero' => $numero,
                'fecha_inicio' => $fecha,
                'estado' => EstadoCiclo::Abierto,
                'producto_crediticio_id' => $productoId ?? $fila->producto_crediticio_id,
                'integrantes_al_inicio' => $integrantes->count(),
                'abierto_por' => $usuarioId,
            ]));
            foreach ($integrantes as $integrante) {
                ParticipacionCiclo::query()->create([
                    'ciclo_grupo_id' => $ciclo->id,
                    'integrante_grupo_id' => $integrante->id,
                    'cargo' => $integrante->cargo->value,
                    'monto_solicitado' => $montos[$integrante->id] ?? null,
                ]);
            }
            $fila->ciclo_actual = $numero;
            $fila->save();

            $this->auditoria->registrar('grupos.ciclo.iniciar', $ciclo, null, ['grupo' => $fila->clave, 'numero' => $numero, 'integrantes' => $integrantes->count()]);
            $this->outbox->registrar('grupos.ciclo_iniciado', 'grupo_solidario', $fila->id, [
                'grupo_uuid' => $fila->uuid, 'ciclo_uuid' => $ciclo->uuid, 'numero' => $numero, 'integrantes' => $integrantes->count(),
            ]);

            return $ciclo;
        });
    }

    public function cerrarCiclo(CicloGrupo $ciclo, ?string $fechaFin = null, ?string $motivo = null, bool $cancelar = false, ?int $usuarioId = null): CicloGrupo
    {
        return DB::transaction(function () use ($ciclo, $fechaFin, $motivo, $cancelar, $usuarioId) {
            $grupo = $this->bloquear($ciclo->grupo);
            /** @var CicloGrupo $fila */
            $fila = CicloGrupo::query()->whereKey($ciclo->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoCiclo::Abierto) {
                throw new ErrorGrupos('ciclo_no_abierto', 'El ciclo ya está cerrado.', null, 409);
            }
            $fecha = $fechaFin ?? CarbonImmutable::today()->toDateString();
            if (CarbonImmutable::parse($fecha)->lessThan($fila->fecha_inicio)) {
                throw new ErrorGrupos('fecha_invalida', 'El cierre no puede ser anterior al inicio del ciclo.');
            }
            if ($cancelar && ($motivo === null || trim($motivo) === '')) {
                throw new ErrorGrupos('motivo_requerido', 'Cancelar un ciclo exige motivo.');
            }

            $estado = $cancelar ? EstadoCiclo::Cancelado : EstadoCiclo::Cerrado;
            $fila->fill(['estado' => $estado, 'fecha_fin' => $fecha, 'motivo_cierre' => $motivo, 'cerrado_por' => $usuarioId])->save();

            $this->auditoria->registrar('grupos.ciclo.cerrar', $fila, ['estado' => 'abierto'], ['estado' => $estado->value], ['motivo' => $motivo, 'grupo' => $grupo->clave]);
            $this->outbox->registrar($cancelar ? 'grupos.ciclo_cancelado' : 'grupos.ciclo_cerrado', 'grupo_solidario', $grupo->id, [
                'grupo_uuid' => $grupo->uuid, 'ciclo_uuid' => $fila->uuid, 'numero' => $fila->numero,
            ]);

            return $fila;
        });
    }

    /**
     * Para Créditos/Originación: liga el crédito grupal y/o los individuales al ciclo (ids internos).
     *
     * @param  array<int, int>  $creditosPorIntegrante  integrante_grupo_id => credito_id
     */
    public function asociarCreditos(CicloGrupo $ciclo, ?int $creditoGrupalId, array $creditosPorIntegrante = [], ?int $solicitudId = null): CicloGrupo
    {
        return DB::transaction(function () use ($ciclo, $creditoGrupalId, $creditosPorIntegrante, $solicitudId) {
            /** @var CicloGrupo $fila */
            $fila = CicloGrupo::query()->whereKey($ciclo->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== EstadoCiclo::Abierto) {
                throw new ErrorGrupos('ciclo_no_abierto', 'Solo un ciclo abierto recibe créditos.', null, 409);
            }
            $fila->fill(array_filter(['credito_grupal_id' => $creditoGrupalId, 'solicitud_credito_id' => $solicitudId], fn ($v) => $v !== null))->save();
            foreach ($creditosPorIntegrante as $integranteId => $creditoId) {
                $actualizadas = ParticipacionCiclo::query()->where('ciclo_grupo_id', $fila->id)->where('integrante_grupo_id', $integranteId)->update(['credito_id' => $creditoId]);
                if ($actualizadas !== 1) {
                    throw new ErrorGrupos('integrante_no_participa', 'La integrante no participa en el ciclo.');
                }
            }
            $this->auditoria->registrar('grupos.ciclo.asociar_creditos', $fila, null, ['credito_grupal_id' => $creditoGrupalId, 'individuales' => count($creditosPorIntegrante)]);
            $this->outbox->registrar('grupos.creditos_asociados', 'ciclo_grupo', $fila->id, ['ciclo_uuid' => $fila->uuid, 'credito_grupal_id' => $creditoGrupalId]);

            return $fila;
        });
    }

    /**
     * Valida si el grupo puede iniciar un ciclo / solicitar crédito: estado activo, sin ciclo abierto,
     * integrantes dentro de [mínimo, máximo], presidenta, personas activas y SIN bloqueos vigentes
     * (VerificadorBloqueos, operación indicada).
     */
    public function validarElegibilidad(GrupoSolidario $grupo, string $operacion = 'originacion'): ResultadoElegibilidadGrupo
    {
        $motivos = [];
        $limites = $this->limites->resolver($grupo->producto_crediticio_id);
        $integrantes = IntegranteGrupo::query()->with('persona')->where('grupo_solidario_id', $grupo->id)->whereNull('fecha_baja')->get();
        $activas = $integrantes->count();

        if ($grupo->estado !== EstadoGrupo::Activo) {
            $motivos[] = 'estado';
        }
        if ($this->cicloAbierto($grupo) !== null) {
            $motivos[] = 'ciclo_abierto';
        }
        if ($activas < $limites->minimo) {
            $motivos[] = 'integrantes_insuficientes';
        }
        if ($activas > $limites->maximo) {
            $motivos[] = 'integrantes_excedidos';
        }
        if (! $integrantes->contains(fn (IntegranteGrupo $i) => $i->cargo === CargoIntegrante::Presidenta)) {
            $motivos[] = 'sin_presidenta';
        }

        $bloqueadas = [];
        $inactiva = false;
        foreach ($integrantes as $integrante) {
            if ($integrante->persona->estado !== EstadoPersona::Activa) {
                $inactiva = true;
            }
            $bloqueos = $this->bloqueos->verificar($integrante->persona_id, $operacion);
            if ($bloqueos !== []) {
                $bloqueadas[] = [
                    'integrante_uuid' => $integrante->uuid,
                    'persona_uuid' => $integrante->persona->uuid,
                    'bloqueos' => array_map(fn ($b) => $b->aArreglo(), $bloqueos),
                ];
            }
        }
        if ($inactiva) {
            $motivos[] = 'persona_inactiva';
        }
        if ($bloqueadas !== []) {
            $motivos[] = 'integrantes_bloqueadas';
        }

        return new ResultadoElegibilidadGrupo($motivos === [], $motivos, $activas, $limites, $bloqueadas);
    }

    /** Integrantes activas por sexo (personas_fisicas.sexo). */
    public function conteoPorSexo(GrupoSolidario $grupo): ConteoSexo
    {
        return $this->conteosPorSexo([$grupo->id])[$grupo->id] ?? new ConteoSexo(0, 0, 0, 0);
    }

    /**
     * Conteo H/M para varios grupos en una sola consulta (reportes).
     *
     * @param  list<int>  $grupoIds
     * @return array<int, ConteoSexo>
     */
    public function conteosPorSexo(array $grupoIds): array
    {
        if ($grupoIds === []) {
            return [];
        }

        $filas = DB::table('integrantes_grupo as i')
            ->leftJoin('personas_fisicas as pf', 'pf.persona_id', '=', 'i.persona_id')
            ->where('i.empresa_id', app(ContextoEmpresa::class)->idRequerido())
            ->whereIn('i.grupo_solidario_id', $grupoIds)
            ->whereNull('i.fecha_baja')
            ->groupBy('i.grupo_solidario_id')
            ->selectRaw("i.grupo_solidario_id,
                count(*) filter (where pf.sexo = 'H') as hombres,
                count(*) filter (where pf.sexo = 'M') as mujeres,
                count(*) filter (where pf.sexo = 'X') as otros,
                count(*) filter (where pf.sexo is null) as sin_dato")
            ->get();

        $resultado = [];
        foreach ($filas as $f) {
            $resultado[(int) $f->grupo_solidario_id] = new ConteoSexo((int) $f->hombres, (int) $f->mujeres, (int) $f->otros, (int) $f->sin_dato);
        }

        return $resultado;
    }

    public function cicloAbierto(GrupoSolidario $grupo): ?CicloGrupo
    {
        return CicloGrupo::query()->where('grupo_solidario_id', $grupo->id)->where('estado', EstadoCiclo::Abierto->value)->first();
    }

    public function contarActivas(GrupoSolidario $grupo): int
    {
        return IntegranteGrupo::query()->where('grupo_solidario_id', $grupo->id)->whereNull('fecha_baja')->count();
    }

    /**
     * Ubicaciones de reunión de varios grupos en una consulta (listados sin N+1).
     *
     * @param  list<int>  $grupoIds
     * @return array<int, array{latitud: string, longitud: string}>
     */
    public function ubicaciones(array $grupoIds): array
    {
        if ($grupoIds === []) {
            return [];
        }

        $filas = DB::table('grupos_solidarios')
            ->where('empresa_id', app(ContextoEmpresa::class)->idRequerido())
            ->whereIn('id', $grupoIds)->whereNotNull('ubicacion_reunion')
            ->get(['id', DB::raw('ST_Y(ubicacion_reunion::geometry)::text AS lat'), DB::raw('ST_X(ubicacion_reunion::geometry)::text AS lng')]);

        $resultado = [];
        foreach ($filas as $f) {
            $resultado[(int) $f->id] = ['latitud' => (string) $f->lat, 'longitud' => (string) $f->lng];
        }

        return $resultado;
    }

    /** @return array{latitud: string, longitud: string}|null */
    public function ubicacion(GrupoSolidario $grupo): ?array
    {
        $fila = DB::selectOne('SELECT ST_Y(ubicacion_reunion::geometry)::text AS lat, ST_X(ubicacion_reunion::geometry)::text AS lng FROM grupos_solidarios WHERE id = ? AND empresa_id = ? AND ubicacion_reunion IS NOT NULL', [$grupo->id, $grupo->empresa_id]);

        return $fila === null ? null : ['latitud' => (string) $fila->lat, 'longitud' => (string) $fila->lng];
    }

    private function bloquear(GrupoSolidario $grupo): GrupoSolidario
    {
        /** @var GrupoSolidario $fila */
        $fila = GrupoSolidario::query()->whereKey($grupo->id)->lockForUpdate()->firstOrFail();

        return $fila;
    }

    private function tieneCargo(GrupoSolidario $grupo, CargoIntegrante $cargo): bool
    {
        return IntegranteGrupo::query()->where('grupo_solidario_id', $grupo->id)->whereNull('fecha_baja')->where('cargo', $cargo->value)->exists();
    }

    private function exigirCargoLibre(GrupoSolidario $grupo, CargoIntegrante $cargo, ?int $excepto): void
    {
        $ocupado = IntegranteGrupo::query()->where('grupo_solidario_id', $grupo->id)->whereNull('fecha_baja')->where('cargo', $cargo->value)
            ->when($excepto !== null, fn ($q) => $q->where('id', '<>', $excepto))->exists();
        if ($ocupado) {
            throw new ErrorGrupos('cargo_ocupado', "El cargo {$cargo->value} ya está asignado a otra integrante activa.", null, 409);
        }
    }

    private function validarNodo(mixed $nodoId, int $sucursalId): void
    {
        if ($nodoId === null) {
            return;
        }
        $nodo = NodoOperativo::query()->where('id', $nodoId)->first();
        if ($nodo === null || $nodo->sucursal_id !== $sucursalId) {
            throw new ErrorGrupos('nodo_invalido', 'El nodo no existe o no pertenece a la sucursal del grupo.');
        }
    }

    private function fijarUbicacion(GrupoSolidario $grupo, mixed $latitud, mixed $longitud): void
    {
        if ($latitud === null || $longitud === null) {
            DB::update('UPDATE grupos_solidarios SET ubicacion_reunion = NULL WHERE id = ?', [$grupo->id]);

            return;
        }
        DB::update(
            'UPDATE grupos_solidarios SET ubicacion_reunion = ST_SetSRID(ST_MakePoint(?::numeric, ?::numeric), 4326)::geography WHERE id = ?',
            [(string) $longitud, (string) $latitud, $grupo->id]
        );
    }

    private function historial(GrupoSolidario $grupo, ?EstadoGrupo $de, EstadoGrupo $a, ?string $motivo, ?int $usuarioId): void
    {
        HistorialEstadoGrupo::query()->create([
            'grupo_solidario_id' => $grupo->id,
            'estado_anterior' => $de?->value,
            'estado_nuevo' => $a->value,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'usuario_id' => $usuarioId,
        ]);
    }

    /**
     * Traduce violaciones de los índices únicos parciales (carreras) a errores de negocio 409.
     *
     * @template T
     *
     * @param  \Closure(): T  $operacion
     * @return T
     */
    private function insertarUnico(\Closure $operacion): mixed
    {
        try {
            return DB::transaction($operacion);
        } catch (QueryException $e) {
            if ($e->getCode() === '23505') {
                throw new ErrorGrupos('conflicto_unicidad', 'La operación viola una regla de unicidad del grupo (integrante, cargo o ciclo abierto).', null, 409);
            }
            throw $e;
        }
    }
}
