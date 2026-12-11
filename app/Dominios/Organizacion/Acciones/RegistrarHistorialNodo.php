<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Modelos\HistorialAsignacionNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Nucleo\Auditoria\Auditoria;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Aplica un cambio al nodo (bajo bloqueo) y cierra/abre el renglón vigente del historial.
 * Uso interno de CambiarEstadoNodo y AsignarResponsableNodo.
 */
final class RegistrarHistorialNodo
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  Closure(NodoOperativo): array{accion: string, antes: array<string, mixed>, despues: array<string, mixed>}  $cambio
     */
    public function ejecutar(NodoOperativo $nodo, Closure $cambio, ?string $motivo): NodoOperativo
    {
        return DB::transaction(function () use ($nodo, $cambio, $motivo): NodoOperativo {
            /** @var NodoOperativo $n */
            $n = NodoOperativo::query()->whereKey($nodo->id)->lockForUpdate()->firstOrFail();
            $resultado = $cambio($n);
            $n->save();

            $ahora = now();
            HistorialAsignacionNodo::query()->where('nodo_operativo_id', $n->id)->whereNull('vigente_hasta')->update(['vigente_hasta' => $ahora]);
            HistorialAsignacionNodo::query()->create([
                'nodo_operativo_id' => $n->id,
                'responsable_usuario_id' => $n->responsable_usuario_id,
                'estado_operativo' => $n->estado_operativo,
                'vigente_desde' => $ahora,
                'motivo' => $motivo === null ? null : mb_substr($motivo, 0, 300),
                'registrado_por' => Auth::id(),
            ]);

            $this->auditoria->registrar($resultado['accion'], $n, $resultado['antes'], $resultado['despues'], ['motivo' => $motivo]);

            return $n;
        });
    }
}
