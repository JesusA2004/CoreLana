<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

/**
 * Parámetros del dominio con valores por defecto (sobrescribibles en config('riesgos.*') si se
 * publica config/riesgos.php). Centralizados aquí para no dispersar config() con defaults.
 */
final class ParametrosRiesgos
{
    /** Vigencia del consentimiento de consulta a buró (días desde otorgado_en). */
    public static function vigenciaConsentimientoDias(): int
    {
        return (int) config('riesgos.buro.vigencia_consentimiento_dias', 1095);
    }

    public static function timeoutSegundos(): int
    {
        return (int) config('riesgos.buro.timeout_segundos', 20);
    }

    public static function timeoutConexionSegundos(): int
    {
        return (int) config('riesgos.buro.timeout_conexion_segundos', 5);
    }

    /** Reintentos adicionales ante error de conexión, 429 o 5xx. */
    public static function reintentos(): int
    {
        return (int) config('riesgos.buro.reintentos', 2);
    }

    public static function esperaReintentoMs(): int
    {
        return (int) config('riesgos.buro.espera_reintento_ms', 300);
    }

    /** Minutos tras los cuales una consulta pendiente (proceso caído a media llamada) puede reintentarse. */
    public static function minutosPendienteVencida(): int
    {
        return (int) config('riesgos.buro.minutos_pendiente_vencida', 5);
    }

    /**
     * Nivel de transacción "exterior" permitido al llamar al proveedor (0 en operación; las pruebas con
     * RefreshDatabase lo fijan en 1). Llamar al proveedor dentro de una transacción viola ADR 0006.
     */
    public static function nivelTransaccionBase(): int
    {
        return (int) config('riesgos.buro.nivel_transaccion_base', 0);
    }

    public static function disco(): string
    {
        return (string) config('riesgos.buro.disco', config('documentos.disco', 'local'));
    }

    /** Directorio raíz permitido para certificados/llaves de proveedores (anti lectura arbitraria). */
    public static function directorioSecretos(): string
    {
        return (string) config('riesgos.buro.directorio_secretos', storage_path('app/secretos/buro'));
    }

    /** Umbral pg_trgm similarity() para coincidencias por nombre. */
    public static function umbralSimilitudNombre(): float
    {
        return (float) config('riesgos.listas.umbral_similitud', 0.6);
    }

    public static function maxBytesListaCsv(): int
    {
        return (int) config('riesgos.listas.max_kb', 20480);
    }

    /** Alertas: número de créditos activos a partir del cual se alerta. */
    public static function umbralMultiplesCreditos(): int
    {
        return (int) config('riesgos.alertas.multiples_creditos', 2);
    }

    /** Alertas: fracción de la cartera total en una sola persona (0.05 = 5 %). */
    public static function umbralConcentracion(): string
    {
        return (string) config('riesgos.alertas.concentracion', '0.05');
    }

    /** Alertas: días de atraso mínimos para considerar "atraso creciente". */
    public static function umbralAtrasoCreciente(): int
    {
        return (int) config('riesgos.alertas.atraso_minimo_dias', 8);
    }
}
