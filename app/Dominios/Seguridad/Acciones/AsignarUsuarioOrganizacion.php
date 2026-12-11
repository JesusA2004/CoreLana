<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Seguridad\Enums\NivelAmbito;
use App\Dominios\Seguridad\Modelos\AsignacionOrganizacional;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Asigna a un usuario un ámbito organizacional (empresa/región/zona/sucursal/nodo/caja) en la
 * empresa en contexto, con rol opcional. Si hay rol, también se asigna en spatie (team = empresa).
 */
final class AsignarUsuarioOrganizacion
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly Autorizador $autorizador,
    ) {}

    /**
     * @param  Region|Zona|Sucursal|NodoOperativo|null  $unidad  null = toda la empresa
     */
    public function ejecutar(
        User $usuario,
        Region|Zona|Sucursal|NodoOperativo|null $unidad = null,
        ?Rol $rol = null,
        ?int $cajaId = null,
        ?DateTimeInterface $desde = null,
        ?DateTimeInterface $hasta = null,
        ?User $actor = null,
    ): AsignacionOrganizacional {
        $empresaId = $this->contexto->idRequerido();

        if ($rol !== null && $rol->empresa_id !== $empresaId) {
            throw new InvalidArgumentException('El rol no pertenece a la empresa en contexto.');
        }

        [$nivel, $columnas] = match (true) {
            $cajaId !== null => [NivelAmbito::Caja, ['caja_id' => $cajaId]],
            $unidad instanceof Region => [NivelAmbito::Region, ['region_id' => $unidad->id]],
            $unidad instanceof Zona => [NivelAmbito::Zona, ['zona_id' => $unidad->id]],
            $unidad instanceof Sucursal => [NivelAmbito::Sucursal, ['sucursal_id' => $unidad->id]],
            $unidad instanceof NodoOperativo => [NivelAmbito::Nodo, ['nodo_operativo_id' => $unidad->id]],
            default => [NivelAmbito::Empresa, []],
        };

        if ($actor !== null) {
            $this->autorizador->verificar($actor, 'seguridad.asignacion.crear', new AmbitoOperacion(
                $empresaId,
                $columnas['region_id'] ?? null,
                $columnas['zona_id'] ?? null,
                $columnas['sucursal_id'] ?? null,
                $columnas['nodo_operativo_id'] ?? null,
                $columnas['caja_id'] ?? null,
            ));
        }

        return DB::transaction(function () use ($usuario, $rol, $nivel, $columnas, $desde, $hasta, $actor, $empresaId): AsignacionOrganizacional {
            $asignacion = AsignacionOrganizacional::query()->create([
                'usuario_id' => $usuario->id,
                'role_id' => $rol?->id,
                'nivel' => $nivel,
                ...$columnas,
                'vigente_desde' => $desde ?? now(),
                'vigente_hasta' => $hasta,
                'activa' => true,
                'asignado_por' => $actor?->id,
            ]);

            if ($rol !== null) {
                DB::table('model_has_roles')->insertOrIgnore([
                    'role_id' => $rol->id,
                    'model_type' => $usuario->getMorphClass(),
                    'model_id' => $usuario->id,
                    'empresa_id' => $empresaId,
                ]);
            }

            $this->auditoria->registrar('seguridad.asignacion.creada', $asignacion, null, [
                'usuario_uuid' => $usuario->uuid,
                'nivel' => $nivel->value,
                'rol' => $rol?->name,
                ...$columnas,
            ]);

            return $asignacion;
        });
    }
}
