<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Desembolsos\Contratos\ProveedorDispersion;
use App\Dominios\Desembolsos\Datos\OrdenDispersion;
use App\Dominios\Desembolsos\Datos\RespuestaDispersion;
use App\Dominios\Tesoreria\Servicios\ValidadorClabe;
use App\Nucleo\Tenancy\ContextoEmpresa;

/**
 * Simulador SPEI determinista (sandbox; nunca llama a un banco). Regla por los centavos del monto:
 *
 *   .13 → rechazado en el PRIMER intento («cuenta_inexistente»), exitoso en los reintentos.
 *   .14 → siempre rechazado («cuenta_bloqueada»).
 *   .99 → pendiente (en tránsito): se confirma con consultar() o con la importación de confirmación.
 *   otro → exitoso; clave de rastreo determinista SIM + aaaammdd + 12 hex de la referencia.
 *
 * Una CLABE con dígito verificador inválido se rechaza siempre («clabe_invalida»).
 */
final class SimuladorDispersion implements ProveedorDispersion
{
    /** @var array<string, RespuestaDispersion> envíos conocidos (por referencia) */
    private static array $enviados = [];

    public function clave(): string
    {
        return 'simulador';
    }

    public function dispersar(OrdenDispersion $orden): RespuestaDispersion
    {
        $centavos = substr((string) $orden->monto->toScale(2), -2);
        $resumen = ['proveedor' => 'simulador', 'referencia' => $orden->referenciaEnvio, 'intento' => $orden->numeroIntento];

        $respuesta = match (true) {
            ! ValidadorClabe::esValida($orden->clabeBeneficiario) => new RespuestaDispersion(RespuestaDispersion::RECHAZADO, motivo: 'clabe_invalida', resumen: $resumen + ['codigo' => 'R01']),
            $centavos === '13' && $orden->numeroIntento === 1 => new RespuestaDispersion(RespuestaDispersion::RECHAZADO, motivo: 'cuenta_inexistente', resumen: $resumen + ['codigo' => 'R02']),
            $centavos === '14' => new RespuestaDispersion(RespuestaDispersion::RECHAZADO, motivo: 'cuenta_bloqueada', resumen: $resumen + ['codigo' => 'R03']),
            $centavos === '99' => new RespuestaDispersion(RespuestaDispersion::PENDIENTE, resumen: $resumen + ['codigo' => 'P00']),
            default => $this->exitoso($orden, $resumen),
        };
        self::$enviados[self::llave($orden->referenciaEnvio)] = $respuesta->estado === RespuestaDispersion::PENDIENTE ? $this->exitoso($orden, $resumen) : $respuesta;

        return $respuesta;
    }

    public function consultar(string $referenciaEnvio): ?RespuestaDispersion
    {
        return self::$enviados[self::llave($referenciaEnvio)] ?? null;
    }

    /** Las referencias (folios) son por empresa: la memoria del simulador también. */
    private static function llave(string $referencia): string
    {
        return app(ContextoEmpresa::class)->id().'|'.$referencia;
    }

    public static function claveRastreo(string $referenciaEnvio, string $fecha): string
    {
        return 'SIM'.str_replace('-', '', $fecha).strtoupper(substr(hash('sha256', $referenciaEnvio), 0, 12));
    }

    /**
     * @param  array<string, mixed>  $resumen
     */
    private function exitoso(OrdenDispersion $orden, array $resumen): RespuestaDispersion
    {
        return new RespuestaDispersion(RespuestaDispersion::EXITOSO, self::claveRastreo($orden->referenciaEnvio, $orden->fecha->toDateString()), null, $orden->fecha, $resumen + ['codigo' => '00']);
    }
}
