<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Modelos\Delegacion;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

final class RevocarDelegacion
{
    public function __construct(private readonly Auditoria $auditoria, private readonly Autorizador $autorizador) {}

    public function ejecutar(Delegacion $delegacion, User $actor): void
    {
        // El propio delegante puede revocar siempre; otros requieren permiso.
        if ($actor->id !== $delegacion->delegante_id) {
            $this->autorizador->verificar($actor, 'seguridad.delegacion.revocar');
        }

        DB::transaction(function () use ($delegacion, $actor): void {
            $delegacion->forceFill(['revocada_en' => now(), 'revocada_por' => $actor->id])->save();
            $this->auditoria->registrar('seguridad.delegacion.revocada', $delegacion);
        });
    }
}
