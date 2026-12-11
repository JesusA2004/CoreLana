<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Comite;
use App\Dominios\Originacion\Modelos\MiembroComite;
use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudSesionComite;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Comités de crédito (empresa o sucursal), miembros y sesiones. Al abrir una sesión se copian
 * el quórum y el número de miembros activos (base de la mayoría absoluta). Una sesión con
 * puntos pendientes no puede cerrarse.
 */
final class GestionarComites
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array{nombre: string, quorum: int, sucursal_id?: int|null, miembros?: list<array{usuario_id: int, rol: string}>}  $datos
     */
    public function crear(array $datos, User $usuario): Comite
    {
        return DB::transaction(function () use ($datos, $usuario) {
            $comite = Comite::create([
                'nombre' => $datos['nombre'],
                'quorum' => $datos['quorum'],
                'sucursal_id' => $datos['sucursal_id'] ?? null,
                'activo' => true,
                'creado_por' => $usuario->id,
            ]);
            foreach ($datos['miembros'] ?? [] as $m) {
                MiembroComite::create(['comite_id' => $comite->id, 'usuario_id' => $m['usuario_id'], 'rol' => $m['rol'], 'activo' => true]);
            }
            $this->exigirQuorumAlcanzable($comite);
            $this->auditoria->registrar('originacion.comite.creado', $comite, null, ['nombre' => $comite->nombre, 'quorum' => $comite->quorum, 'miembros' => count($datos['miembros'] ?? [])]);

            return $comite;
        });
    }

    public function agregarMiembro(Comite $comite, int $usuarioId, string $rol): MiembroComite
    {
        return DB::transaction(function () use ($comite, $usuarioId, $rol) {
            $miembro = MiembroComite::query()->firstOrNew(['comite_id' => $comite->id, 'usuario_id' => $usuarioId]);
            $miembro->fill(['rol' => $rol, 'activo' => true])->save();
            $this->auditoria->registrar('originacion.comite.miembro_agregado', $comite, null, ['usuario_id' => $usuarioId, 'rol' => $rol]);

            return $miembro;
        });
    }

    public function retirarMiembro(MiembroComite $miembro): MiembroComite
    {
        return DB::transaction(function () use ($miembro) {
            $miembro->forceFill(['activo' => false])->save();
            $this->auditoria->registrar('originacion.comite.miembro_retirado', $miembro, ['activo' => true], ['activo' => false]);

            return $miembro;
        });
    }

    public function abrirSesion(Comite $comite, User $usuario, ?CarbonInterface $fecha = null): SesionComite
    {
        return DB::transaction(function () use ($comite, $usuario, $fecha) {
            /** @var Comite $c */
            $c = Comite::query()->whereKey($comite->id)->lockForUpdate()->firstOrFail();
            if (! $c->activo) {
                throw ErrorOriginacion::conflicto('El comité está inactivo.', 'comite_inactivo');
            }
            $this->exigirQuorumAlcanzable($c);
            $sesion = SesionComite::create([
                'comite_id' => $c->id,
                'fecha_sesion' => $fecha ?? Carbon::now(),
                'estado' => 'abierta',
                'quorum' => $c->quorum,
                'miembros_convocados' => MiembroComite::query()->where('comite_id', $c->id)->where('activo', true)->count(),
                'abierta_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('originacion.sesion_comite.abierta', $sesion, null, ['comite_uuid' => $c->uuid, 'quorum' => $sesion->quorum, 'miembros_convocados' => $sesion->miembros_convocados]);

            return $sesion;
        });
    }

    public function cerrarSesion(SesionComite $sesion): SesionComite
    {
        return DB::transaction(function () use ($sesion) {
            /** @var SesionComite $s */
            $s = SesionComite::query()->whereKey($sesion->id)->lockForUpdate()->firstOrFail();
            if ($s->estado !== 'abierta') {
                throw ErrorOriginacion::conflicto('La sesión ya está cerrada.', 'sesion_cerrada');
            }
            if (SolicitudSesionComite::query()->where('sesion_comite_id', $s->id)->whereNull('resultado')->exists()) {
                throw ErrorOriginacion::conflicto('La sesión tiene solicitudes sin resolver.', 'agenda_pendiente');
            }
            $s->forceFill(['estado' => 'cerrada', 'cerrada_en' => Carbon::now()])->save();
            $this->auditoria->registrar('originacion.sesion_comite.cerrada', $s, ['estado' => 'abierta'], ['estado' => 'cerrada']);

            return $s;
        });
    }

    private function exigirQuorumAlcanzable(Comite $c): void
    {
        $activos = MiembroComite::query()->where('comite_id', $c->id)->where('activo', true)->count();
        if ($c->quorum < 1 || $c->quorum > $activos) {
            throw ErrorOriginacion::validacion(['quorum' => ["El quórum ({$c->quorum}) debe estar entre 1 y el número de miembros activos ({$activos})."]]);
        }
    }
}
