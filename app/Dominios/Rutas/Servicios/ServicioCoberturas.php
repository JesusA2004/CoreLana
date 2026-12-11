<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoCobertura;
use App\Dominios\Rutas\Enums\MotivoCobertura;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\HistorialAsignacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Coberturas de ruta por gestor volante: crear (solicitar) → autorizar (gerente/supervisor del ámbito,
 * distinto del solicitante) → finalizar/cancelar.
 *
 * - Sin traslape por ruta: restricción de exclusión coberturas_ruta_sin_traslape (btree_gist).
 * - El volante pertenece a una sucursal (asignación organizacional) y cubre rutas de ESA sucursal; cubrir
 *   una ruta de otra sucursal marca entre_sucursales y exige autorización regional o superior (permiso
 *   rutas.cobertura.autorizar_entre_sucursales, verificado en el controlador sobre ambas sucursales).
 * - Un volante cubre varias rutas a la vez salvo que rutas.cobertura.volante_multiples_rutas = false.
 * - Al autorizar se abre un renglón rol=volante en historial_asignaciones_ruta (vigente_desde/hasta de
 *   la cobertura) para que los reportes distingan "gestor vigente" (titular) de "quién operó/cobró".
 */
final class ServicioCoberturas
{
    public const EVENTO_AUTORIZADA = 'rutas.cobertura_autorizada';

    public const EVENTO_FINALIZADA = 'rutas.cobertura_finalizada';

    public function __construct(
        private readonly ConfiguracionRutas $config,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array{motivo: string, detalle?: string|null, desde: CarbonImmutable, hasta?: CarbonImmutable|null}  $datos
     */
    public function crear(Ruta $ruta, User $volante, array $datos, User $solicitante): CoberturaRuta
    {
        if ($ruta->esGestor($volante->id)) {
            throw new ErrorRutas('volante_invalido', 'El volante no puede ser gestor titular ni suplente de la ruta.');
        }

        $hasta = $datos['hasta'] ?? null;

        if ($hasta !== null && $hasta->lessThanOrEqualTo($datos['desde'])) {
            throw new ErrorRutas('vigencia_invalida', 'La fecha final debe ser posterior a la inicial.');
        }

        try {
            return DB::transaction(function () use ($ruta, $volante, $datos, $hasta, $solicitante): CoberturaRuta {
                Ruta::query()->whereKey($ruta->id)->lockForUpdate()->firstOrFail();
                $this->validarVolanteLibre($ruta, $volante->id, $datos['desde'], $hasta, null);
                $sucursales = self::sucursalesDe($volante->id);
                $propia = in_array($ruta->sucursal_id, $sucursales, true);

                $cobertura = CoberturaRuta::query()->create([
                    'ruta_id' => $ruta->id,
                    'gestor_titular_id' => $ruta->gestor_titular_id,
                    'gestor_volante_id' => $volante->id,
                    'sucursal_volante_id' => $propia ? $ruta->sucursal_id : ($sucursales[0] ?? null),
                    'entre_sucursales' => ! $propia,
                    'motivo' => MotivoCobertura::from($datos['motivo']),
                    'detalle' => $datos['detalle'] ?? null,
                    'desde' => $datos['desde'],
                    'hasta' => $hasta,
                    'estado' => EstadoCobertura::Programada,
                    'solicitada_por' => $solicitante->id,
                ]);
                $this->auditoria->registrar('rutas.cobertura.creada', $cobertura, null, [
                    'ruta_id' => $ruta->id, 'volante_id' => $volante->id, 'motivo' => $datos['motivo'],
                ]);

                return $cobertura;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23P01') {
                throw new ErrorRutas('cobertura_traslapada', 'La ruta ya tiene una cobertura en ese periodo.', 409);
            }

            throw $e;
        }
    }

    public function autorizar(CoberturaRuta $cobertura, User $autorizador): CoberturaRuta
    {
        return DB::transaction(function () use ($cobertura, $autorizador): CoberturaRuta {
            /** @var CoberturaRuta $cobertura */
            $cobertura = CoberturaRuta::query()->whereKey($cobertura->id)->lockForUpdate()->firstOrFail();

            if ($cobertura->autorizada_por !== null || ! $cobertura->estado->vigenteOProgramada()) {
                throw new ErrorRutas('cobertura_no_autorizable', 'La cobertura ya fue autorizada o terminó.', 409);
            }

            $ahora = CarbonImmutable::now();
            $cobertura->autorizada_por = $autorizador->id;
            $cobertura->autorizada_en = $ahora;

            if ($cobertura->desde->lessThanOrEqualTo($ahora)) {
                $cobertura->estado = EstadoCobertura::Activa;
            }

            $cobertura->save();

            HistorialAsignacionRuta::query()->create([
                'ruta_id' => $cobertura->ruta_id,
                'usuario_id' => $cobertura->gestor_volante_id,
                'rol' => RolAsignacionRuta::Volante,
                'cobertura_id' => $cobertura->id,
                'vigente_desde' => $cobertura->desde,
                'vigente_hasta' => $cobertura->hasta,
                'motivo' => $cobertura->motivo->value,
                'registrado_por' => $autorizador->id,
            ]);

            $this->auditoria->registrar('rutas.cobertura.autorizada', $cobertura);
            $this->outbox->registrar(self::EVENTO_AUTORIZADA, 'cobertura_ruta', $cobertura->id, $this->carga($cobertura));

            return $cobertura;
        });
    }

    /**
     * Finaliza (si ya inició) o cancela (si no ha iniciado) una cobertura. Cierra su renglón de historial.
     */
    public function finalizar(CoberturaRuta $cobertura, User $actor, ?string $motivo = null): CoberturaRuta
    {
        return DB::transaction(function () use ($cobertura, $actor, $motivo): CoberturaRuta {
            /** @var CoberturaRuta $cobertura */
            $cobertura = CoberturaRuta::query()->whereKey($cobertura->id)->lockForUpdate()->firstOrFail();
            $ahora = CarbonImmutable::now();
            $destino = $cobertura->desde->greaterThan($ahora) ? EstadoCobertura::Cancelada : EstadoCobertura::Finalizada;

            if (! $cobertura->estado->puedeTransitarA($destino)) {
                throw new ErrorRutas('cobertura_terminada', 'La cobertura ya terminó.', 409);
            }

            $cobertura->estado = $destino;
            $cobertura->finalizada_por = $actor->id;
            $cobertura->finalizada_en = $ahora;

            if ($destino === EstadoCobertura::Finalizada && ($cobertura->hasta === null || $cobertura->hasta->greaterThan($ahora))) {
                $cobertura->hasta = $ahora;
            }

            $cobertura->save();

            HistorialAsignacionRuta::query()->where('cobertura_id', $cobertura->id)->update([
                'vigente_hasta' => $destino === EstadoCobertura::Cancelada ? $cobertura->desde : $cobertura->hasta,
            ]);

            $this->auditoria->registrar('rutas.cobertura.'.$destino->value, $cobertura, null, null, ['motivo' => $motivo]);
            $this->outbox->registrar(self::EVENTO_FINALIZADA, 'cobertura_ruta', $cobertura->id, $this->carga($cobertura));

            return $cobertura;
        });
    }

    /**
     * Sucursales a las que pertenece el usuario (asignaciones organizacionales activas de nivel sucursal).
     *
     * @return list<int>
     */
    public static function sucursalesDe(int $usuarioId): array
    {
        $ahora = CarbonImmutable::now();

        return array_values(DB::table('asignaciones_organizacionales')
            ->where('empresa_id', app(ContextoEmpresa::class)->idRequerido())
            ->where('usuario_id', $usuarioId)->where('activa', true)->whereNotNull('sucursal_id')
            ->where('vigente_desde', '<=', $ahora)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $ahora))
            ->orderBy('id')->pluck('sucursal_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
    }

    private function validarVolanteLibre(Ruta $ruta, int $volanteId, CarbonImmutable $desde, ?CarbonImmutable $hasta, ?int $excluir): void
    {
        if ($this->config->booleano($ruta->empresa_id, 'rutas.cobertura.volante_multiples_rutas')) {
            return;
        }

        $ocupado = CoberturaRuta::query()
            ->where('gestor_volante_id', $volanteId)
            ->where('ruta_id', '<>', $ruta->id)
            ->whereIn('estado', [EstadoCobertura::Programada->value, EstadoCobertura::Activa->value])
            ->when($excluir !== null, fn ($q) => $q->whereKeyNot($excluir))
            ->when($hasta !== null, fn ($q) => $q->where('desde', '<', $hasta))
            ->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>', $desde))
            ->exists();

        if ($ocupado) {
            throw new ErrorRutas('volante_ocupado', 'El volante ya cubre otra ruta en ese periodo.', 409);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function carga(CoberturaRuta $c): array
    {
        $uuid = fn (?int $id) => $id === null ? null : (string) DB::table('users')->where('id', $id)->value('uuid');

        return [
            'version' => 1,
            'cobertura_uuid' => $c->uuid,
            'ruta_uuid' => (string) DB::table('rutas')->where('id', $c->ruta_id)->value('uuid'),
            'gestor_titular_uuid' => $uuid($c->gestor_titular_id),
            'gestor_volante_uuid' => $uuid($c->gestor_volante_id),
            'motivo' => $c->motivo->value,
            'entre_sucursales' => $c->entre_sucursales,
            'estado' => $c->estado->value,
            'desde' => $c->desde->toIso8601String(),
            'hasta' => $c->hasta?->toIso8601String(),
            'destinatarios' => array_values(array_filter([$uuid($c->gestor_volante_id), $uuid($c->gestor_titular_id)])),
        ];
    }
}
