<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoDispositivo;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Autoriza, bloquea o revoca un dispositivo. Bloquear/revocar elimina sus tokens (sesiones).
 */
final class CambiarEstadoDispositivo
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(Dispositivo $dispositivo, EstadoDispositivo $destino, ?string $motivo = null): Dispositivo
    {
        return DB::transaction(function () use ($dispositivo, $destino, $motivo): Dispositivo {
            /** @var Dispositivo $d */
            $d = Dispositivo::query()->whereKey($dispositivo->id)->lockForUpdate()->firstOrFail();

            if (! $d->estado->puedeCambiarA($destino)) {
                throw new HttpException(422, "Transición inválida: {$d->estado->value} → {$destino->value}.");
            }

            $anterior = $d->estado;
            $d->estado = $destino;

            if ($destino === EstadoDispositivo::Revocado) {
                $d->revocado_en = now();
                $d->revocado_por = Auth::id() === null ? null : (int) Auth::id();
                $d->motivo_revocacion = $motivo === null ? null : mb_substr($motivo, 0, 300);
            }

            $d->save();

            $tokens = in_array($destino, [EstadoDispositivo::Revocado, EstadoDispositivo::Bloqueado], true)
                ? DB::table('personal_access_tokens')->where('dispositivo_id', $d->id)->delete()
                : 0;

            $this->auditoria->registrar('organizacion.dispositivo.estado_cambiado', $d, ['estado' => $anterior->value], ['estado' => $destino->value], [
                'motivo' => $motivo, 'tokens_revocados' => $tokens,
            ]);

            return $d;
        });
    }
}
