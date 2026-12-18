<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Organizacion\Enums\TipoBaseNodo;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\HistorialAsignacionRuta;
use App\Dominios\Rutas\Modelos\PuntoRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Casos de uso de rutas: alta/edición (área permitida), asignación de gestores con historial,
 * paradas planeadas y "gestor vigente a una fecha" (contrato para Cobranza y Reportes).
 */
final class ServicioRutas
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly ConfiguracionRutas $config,
        private readonly Outbox $outbox,
    ) {}

    /** Gestor titular o suplente asignado a una ruta fuera de un plan de rotación (aviso push al gestor). */
    public const EVENTO_GESTOR_ASIGNADO = 'rutas.gestor_asignado';

    /**
     * Crea o actualiza una ruta. $datos ya validado; claves opcionales en edición.
     *
     * trayecto: lista de [lng, lat] (≥ 2 vértices) o null para quitar el corredor.
     *
     * @param  array<string, mixed>  $datos
     */
    public function guardar(?Ruta $ruta, array $datos, User $actor): Ruta
    {
        $empresaId = $this->contexto->idRequerido();

        return DB::transaction(function () use ($ruta, $datos, $actor, $empresaId): Ruta {
            $nueva = $ruta === null;
            $ruta ??= new Ruta(['creado_por' => $actor->id, 'estado' => EstadoRuta::Activa]);
            $antes = $nueva ? null : $ruta->only(['clave', 'nombre', 'sucursal_id', 'nodo_id', 'geocerca_id', 'radio_corredor_metros', 'tolerancia_metros', 'estado']);

            $ruta->fill(array_intersect_key($datos, array_flip([
                'clave', 'nombre', 'descripcion', 'sucursal_id', 'nodo_id', 'dias_operacion', 'geocerca_id', 'caja_id',
                'tolerancia_metros', 'radio_visita_metros', 'estado',
            ])));

            $this->validarNodo($ruta);
            $this->validarCaja($ruta);

            if (Ruta::query()->where('clave', $ruta->clave)->when($ruta->exists, fn ($q) => $q->whereKeyNot($ruta->id))->exists()) {
                throw new ErrorRutas('clave_duplicada', 'Ya existe una ruta con esa clave.', 409);
            }

            $ruta->save();

            if (array_key_exists('trayecto', $datos)) {
                $this->guardarCorredor($ruta, $datos['trayecto'], $datos['radio_corredor_metros'] ?? null);
            } elseif (array_key_exists('radio_corredor_metros', $datos) && $datos['radio_corredor_metros'] !== null) {
                $this->recalcularCorredor($ruta, (float) $datos['radio_corredor_metros']);
            }

            $ruta->refresh();
            $this->auditoria->registrar($nueva ? 'rutas.ruta.creada' : 'rutas.ruta.actualizada', $ruta, $antes,
                $ruta->only(['clave', 'nombre', 'sucursal_id', 'nodo_id', 'geocerca_id', 'radio_corredor_metros', 'tolerancia_metros', 'estado']),
                ['empresa_id' => $empresaId]);

            return $ruta;
        });
    }

    /**
     * Asigna (o retira con null) el gestor titular/suplente. Cierra el renglón vigente del historial
     * y abre otro desde $desde (por defecto ahora).
     *
     * Con rutas.gestor_una_ruta el titular no puede serlo de otra ruta (restricción diferible
     * rutas_titular_una_ruta). Fuera de una rotación se valida aquí con error claro; dentro de un plan de
     * rotación ($planRotacionId) se deja a la verificación diferida del COMMIT (cadenas y ciclos).
     */
    public function asignarGestor(Ruta $ruta, RolAsignacionRuta $rol, ?User $gestor, User $actor, ?string $motivo = null, ?DateTimeInterface $desde = null, ?int $planRotacionId = null): Ruta
    {
        if ($rol === RolAsignacionRuta::Volante) {
            throw new ErrorRutas('rol_invalido', 'El gestor volante se asigna mediante una cobertura de ruta.');
        }

        $desde = CarbonImmutable::instance($desde ?? CarbonImmutable::now());

        return DB::transaction(function () use ($ruta, $rol, $gestor, $actor, $motivo, $desde, $planRotacionId): Ruta {
            /** @var Ruta $ruta */
            $ruta = Ruta::query()->whereKey($ruta->id)->lockForUpdate()->firstOrFail();
            $columna = $rol === RolAsignacionRuta::Titular ? 'gestor_titular_id' : 'gestor_suplente_id';
            $otra = $rol === RolAsignacionRuta::Titular ? 'gestor_suplente_id' : 'gestor_titular_id';
            $anterior = $ruta->getAttribute($columna);

            if ($gestor !== null && $ruta->getAttribute($otra) === $gestor->id) {
                throw new ErrorRutas('gestor_duplicado', 'El mismo usuario no puede ser titular y suplente de la ruta.');
            }

            if ($anterior === $gestor?->id) {
                return $ruta;
            }

            $exclusivo = $rol === RolAsignacionRuta::Titular && $this->config->booleano($ruta->empresa_id, 'rutas.gestor_una_ruta');

            if ($exclusivo && $gestor !== null && $planRotacionId === null
                && Ruta::query()->where('gestor_titular_id', $gestor->id)->whereKeyNot($ruta->id)->where('titular_exclusivo', true)->exists()) {
                throw new ErrorRutas('gestor_con_ruta', 'El gestor ya es titular de otra ruta; use un plan de rotación.', 409);
            }

            HistorialAsignacionRuta::query()->where('ruta_id', $ruta->id)->where('rol', $rol->value)->whereNull('vigente_hasta')
                ->update(['vigente_hasta' => $desde]);

            if ($gestor !== null) {
                HistorialAsignacionRuta::query()->create([
                    'ruta_id' => $ruta->id,
                    'usuario_id' => $gestor->id,
                    'rol' => $rol,
                    'vigente_desde' => $desde,
                    'motivo' => $motivo,
                    'registrado_por' => $actor->id,
                    'plan_rotacion_id' => $planRotacionId,
                ]);
            }

            $ruta->setAttribute($columna, $gestor?->id);

            if ($rol === RolAsignacionRuta::Titular) {
                $ruta->setAttribute('titular_exclusivo', $exclusivo);
            }
            $ruta->save();

            $this->auditoria->registrar('rutas.ruta.gestor_asignado', $ruta, [$columna => $anterior], [$columna => $gestor?->id], [
                'rol' => $rol->value, 'motivo' => $motivo, 'vigente_desde' => $desde->toIso8601String(), 'plan_rotacion_id' => $planRotacionId,
            ]);

            // La rotación emite su propio evento (rutas.rotacion_ejecutada) con todos los movimientos.
            if ($gestor !== null && $planRotacionId === null) {
                $this->outbox->registrar(self::EVENTO_GESTOR_ASIGNADO, 'ruta', $ruta->id, [
                    'version' => 1,
                    'ruta_uuid' => $ruta->uuid,
                    'ruta_clave' => $ruta->clave,
                    'rol' => $rol->value,
                    'gestor_uuid' => $gestor->uuid,
                    'vigente_desde' => $desde->toIso8601String(),
                ]);
            }

            return $ruta;
        });
    }

    /**
     * Gestor (usuario_id) que cubría la ruta en un instante, según el historial. Contrato para
     * Cobranza/Reportes ("gestor vigente a la fecha_valor").
     */
    public function gestorVigente(Ruta|int $ruta, DateTimeInterface $instante, RolAsignacionRuta $rol = RolAsignacionRuta::Titular): ?int
    {
        $rutaId = $ruta instanceof Ruta ? $ruta->id : $ruta;

        $id = HistorialAsignacionRuta::query()
            ->where('ruta_id', $rutaId)
            ->where('rol', $rol->value)
            ->where('vigente_desde', '<=', $instante)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $instante))
            ->orderByDesc('vigente_desde')
            ->value('usuario_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Reemplaza las paradas planeadas de la ruta (orden según la lista).
     *
     * @param  list<array{cliente_id?: int|null, domicilio_id?: int|null, nombre?: string|null, ventana_inicio?: string|null, ventana_fin?: string|null, dias_semana?: list<int>|null, notas?: string|null}>  $puntos
     */
    public function reemplazarPuntos(Ruta $ruta, array $puntos): Ruta
    {
        return DB::transaction(function () use ($ruta, $puntos): Ruta {
            Ruta::query()->whereKey($ruta->id)->lockForUpdate()->firstOrFail();
            PuntoRuta::query()->where('ruta_id', $ruta->id)->delete();

            foreach ($puntos as $i => $p) {
                $this->validarReferencias($p['cliente_id'] ?? null, $p['domicilio_id'] ?? null);
                PuntoRuta::query()->create([
                    'ruta_id' => $ruta->id,
                    'orden' => $i + 1,
                    'nombre' => $p['nombre'] ?? null,
                    'cliente_id' => $p['cliente_id'] ?? null,
                    'domicilio_id' => $p['domicilio_id'] ?? null,
                    'ventana_inicio' => $p['ventana_inicio'] ?? null,
                    'ventana_fin' => $p['ventana_fin'] ?? null,
                    'dias_semana' => $p['dias_semana'] ?? null,
                    'notas' => $p['notas'] ?? null,
                ]);
            }

            $this->auditoria->registrar('rutas.ruta.puntos_reemplazados', $ruta, null, ['total' => count($puntos)]);

            return $ruta;
        });
    }

    /**
     * El cliente y el domicilio deben ser de la empresa en contexto y coherentes entre sí.
     */
    public function validarReferencias(?int $clienteId, ?int $domicilioId): void
    {
        $cliente = $clienteId === null ? null : Cliente::query()->find($clienteId);
        $domicilio = $domicilioId === null ? null : Domicilio::query()->find($domicilioId);

        if (($clienteId !== null && $cliente === null) || ($domicilioId !== null && $domicilio === null)) {
            throw new ErrorRutas('referencia_invalida', 'El cliente o domicilio no existe.');
        }

        if ($cliente !== null && $domicilio !== null && $domicilio->persona_id !== $cliente->persona_id) {
            throw new ErrorRutas('referencia_invalida', 'El domicilio no pertenece al cliente.');
        }
    }

    /**
     * Una caja por ruta: activa, de la misma empresa (FK compuesta + AlcanceEmpresa) y sucursal, y no
     * asignada a otra ruta (índice único parcial rutas_caja_unica).
     */
    private function validarCaja(Ruta $ruta): void
    {
        if ($ruta->caja_id === null || ! $ruta->isDirty('caja_id') && ! $ruta->isDirty('sucursal_id')) {
            return;
        }

        $caja = DB::table('cajas')->where('empresa_id', $this->contexto->idRequerido())->where('id', $ruta->caja_id)
            ->first(['sucursal_id', 'estado']);

        if ($caja === null) {
            throw new ErrorRutas('caja_invalida', 'La caja no existe en la empresa.');
        }

        if ((int) $caja->sucursal_id !== $ruta->sucursal_id) {
            throw new ErrorRutas('caja_invalida', 'La caja no pertenece a la sucursal de la ruta.');
        }

        if ($caja->estado !== 'activa') {
            throw new ErrorRutas('caja_invalida', 'La caja no está activa.');
        }

        if (Ruta::query()->where('caja_id', $ruta->caja_id)->when($ruta->exists, fn ($q) => $q->whereKeyNot($ruta->id))->exists()) {
            throw new ErrorRutas('caja_asignada', 'La caja ya está asignada a otra ruta.', 409);
        }
    }

    /**
     * Advertencias de consistencia (no bloquean): el gestor titular debería ser el encargado de la caja.
     *
     * @return list<array{codigo: string, mensaje: string}>
     */
    public static function advertencias(Ruta $ruta): array
    {
        if ($ruta->caja_id === null) {
            return [];
        }

        return self::advertenciasConEncargado($ruta, self::encargadosCaja([(int) $ruta->caja_id])[(int) $ruta->caja_id] ?? null);
    }

    /**
     * Encargado vigente de cada caja (historial asignaciones_caja de Caja; si no hay, el responsable declarado).
     *
     * @param  list<int>  $cajas
     * @return array<int, int|null>
     */
    public static function encargadosCaja(array $cajas): array
    {
        if ($cajas === []) {
            return [];
        }
        $vigentes = DB::table('asignaciones_caja')->whereIn('caja_id', $cajas)->where('rol', 'encargado')->whereNull('vigente_hasta')
            ->pluck('usuario_id', 'caja_id')->all();
        $responsables = DB::table('cajas')->whereIn('id', $cajas)->pluck('responsable_usuario_id', 'id')->all();
        $r = [];
        foreach ($cajas as $id) {
            $u = $vigentes[$id] ?? $responsables[$id] ?? null;
            $r[$id] = $u === null ? null : (int) $u;
        }

        return $r;
    }

    /**
     * Igual que advertencias() con el encargado de la caja ya leído (listados: se precarga en lote).
     *
     * @return list<array{codigo: string, mensaje: string}>
     */
    public static function advertenciasConEncargado(Ruta $ruta, mixed $encargado): array
    {
        if ($ruta->caja_id === null) {
            return [];
        }

        if ($encargado === null || $ruta->gestor_titular_id === null || (int) $encargado !== $ruta->gestor_titular_id) {
            return [['codigo' => 'gestor_distinto_encargado_caja', 'mensaje' => 'El gestor titular de la ruta no coincide con el encargado de su caja.']];
        }

        return [];
    }

    private function validarNodo(Ruta $ruta): void
    {
        if ($ruta->nodo_id === null) {
            return;
        }

        $nodo = DB::table('nodos_operativos as n')->join('tipos_nodo as t', 't.id', '=', 'n.tipo_nodo_id')
            ->where('n.empresa_id', $this->contexto->idRequerido())->where('n.id', $ruta->nodo_id)
            ->first(['n.sucursal_id', 't.tipo_base']);

        if ($nodo === null || (int) $nodo->sucursal_id !== $ruta->sucursal_id) {
            throw new ErrorRutas('nodo_invalido', 'El nodo no pertenece a la sucursal de la ruta.');
        }

        if (! TipoBaseNodo::from((string) $nodo->tipo_base)->esMovil()) {
            throw new ErrorRutas('nodo_invalido', 'El nodo de una ruta debe ser de tipo ruta_cobranza o móvil.');
        }
    }

    /**
     * @param  mixed  $trayecto  lista de [lng, lat] o null
     */
    private function guardarCorredor(Ruta $ruta, mixed $trayecto, mixed $radio): void
    {
        if ($trayecto === null) {
            DB::update('UPDATE rutas SET trayecto_planeado = NULL, corredor = NULL, radio_corredor_metros = NULL WHERE id = ?', [$ruta->id]);

            return;
        }

        if (! is_array($trayecto) || count($trayecto) < 2 || ! is_numeric($radio) || (float) $radio <= 0) {
            throw new ErrorRutas('corredor_invalido', 'El trayecto requiere al menos 2 vértices [lng, lat] y radio_corredor_metros > 0.');
        }

        $geojson = json_encode(['type' => 'LineString', 'coordinates' => array_map(
            fn ($v) => [(float) $v[0], (float) $v[1]], array_values($trayecto)
        )], JSON_THROW_ON_ERROR);

        // Una sola sentencia: el CHECK exige trayecto, radio y corredor juntos.
        DB::update(
            'WITH t AS (SELECT ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)::geography AS g)
             UPDATE rutas SET trayecto_planeado = t.g, radio_corredor_metros = ?,
                    corredor = ST_Multi(ST_Buffer(t.g, ?, 8)::geometry)::geography
               FROM t WHERE rutas.id = ?',
            [$geojson, (float) $radio, (float) $radio, $ruta->id]
        );
    }

    private function recalcularCorredor(Ruta $ruta, float $radio): void
    {
        $existe = DB::selectOne('SELECT trayecto_planeado IS NOT NULL AS t FROM rutas WHERE id = ?', [$ruta->id]);

        if (! (bool) ($existe->t ?? false)) {
            throw new ErrorRutas('corredor_invalido', 'La ruta no tiene trayecto planeado.');
        }

        // Polígono del corredor (ST_Buffer) para el mapa y GiST; la evaluación usa la distancia exacta al trayecto.
        DB::update(
            'UPDATE rutas SET radio_corredor_metros = ?, corredor = ST_Multi(ST_Buffer(trayecto_planeado, ?, 8)::geometry)::geography WHERE id = ?',
            [$radio, $radio, $ruta->id]
        );
    }
}
