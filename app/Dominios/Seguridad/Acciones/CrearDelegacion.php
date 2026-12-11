<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Modelos\Delegacion;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Delegación temporal: el delegante cede a otro usuario permisos que ÉL tiene en la empresa,
 * con vigencia obligatoria (máximo 90 días). El delegado actúa dentro del ámbito y límites
 * del delegante. Una delegación no se puede re-delegar.
 */
final class CrearDelegacion
{
    public const DIAS_MAXIMOS = 90;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AutorizadorCoreLana $autorizador,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  list<string>  $permisos
     */
    public function ejecutar(User $delegante, User $delegado, array $permisos, DateTimeInterface $desde, DateTimeInterface $hasta, string $motivo, ?User $actor = null): Delegacion
    {
        $empresaId = $this->contexto->idRequerido();
        $actor ??= $delegante;

        if ($delegante->id === $delegado->id) {
            throw new InvalidArgumentException('No se puede delegar a uno mismo.');
        }

        if ($hasta <= $desde) {
            throw new InvalidArgumentException('La vigencia es inválida.');
        }

        if ($desde->diff($hasta)->days > self::DIAS_MAXIMOS) {
            throw new InvalidArgumentException('La delegación no puede exceder '.self::DIAS_MAXIMOS.' días.');
        }

        if ($permisos === []) {
            throw new InvalidArgumentException('Debe delegar al menos un permiso.');
        }

        $this->autorizador->verificar($actor, 'seguridad.delegacion.crear');

        $propios = $this->autorizador->permisosEfectivos($delegante, $empresaId);

        foreach ($permisos as $permiso) {
            if (! in_array($permiso, $propios, true)) {
                throw new AuthorizationException("El delegante no tiene el permiso {$permiso}.");
            }
        }

        $ids = Permiso::query()->where('guard_name', Permiso::GUARD)->whereIn('name', $permisos)->pluck('id')->all();

        return DB::transaction(function () use ($delegante, $delegado, $desde, $hasta, $motivo, $actor, $ids, $permisos): Delegacion {
            $delegacion = Delegacion::query()->create([
                'delegante_id' => $delegante->id,
                'delegado_id' => $delegado->id,
                'motivo' => $motivo,
                'vigente_desde' => $desde,
                'vigente_hasta' => $hasta,
                'creada_por' => $actor->id,
            ]);

            $delegacion->permisos()->attach($ids);

            $this->auditoria->registrar('seguridad.delegacion.creada', $delegacion, null, [
                'delegante_uuid' => $delegante->uuid,
                'delegado_uuid' => $delegado->uuid,
                'permisos' => $permisos,
                'vigente_desde' => $desde->format(DATE_ATOM),
                'vigente_hasta' => $hasta->format(DATE_ATOM),
            ]);

            return $delegacion;
        });
    }
}
