<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Datos\PlantillaResuelta;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Modelos\PlantillaMensaje;

/**
 * Resuelve el contenido de una clave para un canal, en este orden:
 *  1. plantilla activa de la empresa para ese canal;
 *  2. plantilla de sistema para ese canal (redactada para el canal);
 *  3. plantilla activa de la empresa de otro canal (claves propias de la empresa);
 *  4. plantilla de sistema de otro canal.
 */
final class ResolutorPlantillas
{
    private const ORDEN_ALTERNO = ['in_app', 'push', 'email', 'sms'];

    public function resolver(string $clave, CanalNotificacion $canal, string $idioma = 'es'): ?PlantillaResuelta
    {
        $activas = PlantillaMensaje::query()
            ->where('clave', $clave)
            ->where('idioma', $idioma)
            ->where('activa', true)
            ->get()
            ->keyBy(fn (PlantillaMensaje $p) => $p->canal->value);

        $propia = $activas->get($canal->value);
        if ($propia instanceof PlantillaMensaje) {
            return self::deEmpresa($propia);
        }

        $sistema = PlantillasPredeterminadas::todas()[$clave]['canales'][$canal->value] ?? null;
        if ($sistema !== null) {
            return new PlantillaResuelta($clave, PlantillasPredeterminadas::todas()[$clave]['categoria'], $sistema['asunto'], $sistema['cuerpo'], null, 'sistema');
        }

        foreach (self::ORDEN_ALTERNO as $alterno) {
            $otra = $activas->get($alterno);
            if ($otra instanceof PlantillaMensaje) {
                return self::deEmpresa($otra);
            }
        }

        $predeterminada = PlantillasPredeterminadas::para($clave, $canal);

        return $predeterminada === null ? null
            : new PlantillaResuelta($clave, $predeterminada['categoria'], $predeterminada['asunto'], $predeterminada['cuerpo'], null, 'sistema');
    }

    public function existe(string $clave): bool
    {
        return isset(PlantillasPredeterminadas::todas()[$clave])
            || PlantillaMensaje::query()->where('clave', $clave)->where('activa', true)->exists();
    }

    private static function deEmpresa(PlantillaMensaje $p): PlantillaResuelta
    {
        return new PlantillaResuelta($p->clave, $p->categoria, $p->asunto, $p->cuerpo, $p->version, 'empresa');
    }
}
