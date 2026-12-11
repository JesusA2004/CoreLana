<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Datos\PaginaCambios;
use App\Nucleo\Idempotencia\Idempotencia;
use Illuminate\Support\Facades\DB;

/**
 * Calcula los cambios de una sección comparando el conjunto VIGENTE con la línea base ACUSADA por el dispositivo
 * (estado_elementos_dispositivo).
 *
 *  - Cursor de una sección por instantánea: "v<n>", n = versión acusada de la sección en el dispositivo.
 *    Si el cursor que manda el dispositivo no coincide con la versión acusada en el servidor (dispositivo nuevo,
 *    datos locales borrados, respaldo restaurado), se hace REINICIO: se envía todo y el dispositivo vacía la
 *    sección antes de aplicar.
 *  - Lo no acusado se vuelve a calcular y enviar en la siguiente descarga (entrega garantizada).
 *  - Las bajas (claves en la línea base que ya no están vigentes) son revocaciones y se reenvían hasta el acuse.
 *  - Paginación: orden por clave; las primeras $limite diferencias. El dispositivo acusa y vuelve a pedir.
 */
final class DiferenciadorInstantaneas
{
    public function __construct(private readonly EstadoDispositivos $estados) {}

    /**
     * @param  array<string, array<string, mixed>>  $vigente  clave => datos
     */
    public function diferencias(string $seccion, Dispositivo $dispositivo, array $vigente, ?string $cursor, int $limite, int $versionEsquema): PaginaCambios
    {
        $estado = $this->estados->asegurar($dispositivo);
        $version = $estado->versionSeccion($seccion);
        $reinicio = $cursor !== self::cursor($version);

        /** @var array<string, string> $base */
        $base = $reinicio ? [] : DB::table('estado_elementos_dispositivo')
            ->where('empresa_id', $dispositivo->empresa_id)
            ->where('dispositivo_id', $dispositivo->id)
            ->where('seccion', $seccion)
            ->pluck('hash', 'clave')
            ->all();

        $cambios = [];
        foreach ($vigente as $clave => $datos) {
            $hash = Idempotencia::hash($datos);
            if (($base[$clave] ?? null) !== $hash) {
                $cambios[$clave] = ['hash' => $hash, 'datos' => $datos];
            }
        }
        foreach ($base as $clave => $_) {
            if (! array_key_exists($clave, $vigente)) {
                $cambios[$clave] = ['hash' => null, 'datos' => null];
            }
        }

        ksort($cambios, SORT_STRING);
        $hayMas = count($cambios) > $limite;
        $pagina = array_slice($cambios, 0, max(1, $limite), true);

        $upserts = [];
        $eliminados = [];
        $huellas = [];
        foreach ($pagina as $clave => $cambio) {
            $clave = (string) $clave;
            $huellas[$clave] = $cambio['hash'];
            if ($cambio['datos'] === null) {
                $eliminados[] = $clave;
            } else {
                $upserts[] = ['clave' => $clave, 'datos' => $cambio['datos']];
            }
        }

        $vacia = $upserts === [] && $eliminados === [] && ! $reinicio;
        $resultante = $vacia ? $version : $version + 1;

        return new PaginaCambios(
            seccion: $seccion,
            upserts: $upserts,
            eliminados: $eliminados,
            siguienteCursor: self::cursor($resultante),
            versionEsquema: $versionEsquema,
            hayMas: $hayMas,
            reinicio: $reinicio,
            huellas: $huellas,
            versionBase: $version,
        );
    }

    public static function cursor(int $version): string
    {
        return 'v'.$version;
    }
}
