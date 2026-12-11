<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Modelos\DispositivoSincronizacion;
use App\Nucleo\Folios\Folios;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alta perezosa y consulta del estado de sincronización de un dispositivo.
 * numero_corto: consecutivo por empresa (Folios, serie "dispositivo_sincronizacion") usado en prefijos de folio.
 */
final class EstadoDispositivos
{
    /** @var array<int, DispositivoSincronizacion> */
    private array $cache = [];

    public function __construct(private readonly Folios $folios) {}

    public function asegurar(Dispositivo $dispositivo): DispositivoSincronizacion
    {
        if (isset($this->cache[$dispositivo->id])) {
            return $this->cache[$dispositivo->id];
        }

        $estado = DispositivoSincronizacion::query()->where('dispositivo_id', $dispositivo->id)->first();

        if ($estado === null) {
            DB::transaction(function () use ($dispositivo): void {
                if (DB::table('dispositivos_sincronizacion')->where('empresa_id', $dispositivo->empresa_id)->where('dispositivo_id', $dispositivo->id)->exists()) {
                    return;
                }

                $numero = (int) $this->folios->siguiente('dispositivo_sincronizacion', '', '', 1);
                $ahora = Carbon::now();
                DB::insert(
                    'INSERT INTO dispositivos_sincronizacion (empresa_id, dispositivo_id, usuario_id, numero_corto, plataforma, versiones_acusadas, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?) ON CONFLICT (empresa_id, dispositivo_id) DO NOTHING',
                    [$dispositivo->empresa_id, $dispositivo->id, $dispositivo->usuario_id, $numero, $dispositivo->plataforma->value, '{}', $ahora, $ahora]
                );
            });

            $estado = DispositivoSincronizacion::query()->where('dispositivo_id', $dispositivo->id)->firstOrFail();
        }

        return $this->cache[$dispositivo->id] = $estado;
    }

    /**
     * Estado bloqueado (FOR UPDATE) dentro de la transacción en curso; refresca la caché.
     */
    public function bloquear(Dispositivo $dispositivo): DispositivoSincronizacion
    {
        $this->asegurar($dispositivo);
        $estado = DispositivoSincronizacion::query()->where('dispositivo_id', $dispositivo->id)->lockForUpdate()->firstOrFail();

        return $this->cache[$dispositivo->id] = $estado;
    }

    public function olvidar(Dispositivo $dispositivo): void
    {
        unset($this->cache[$dispositivo->id]);
    }
}
