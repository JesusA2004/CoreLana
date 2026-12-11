<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Contratos;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Datos\CobroDelDiaDispositivo;
use App\Dominios\Sincronizacion\Datos\ElementoCarteraDispositivo;
use App\Dominios\Sincronizacion\Servicios\FuenteCarteraDispositivoNula;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto hacia Créditos (con Personas/Cobranza): cartera asignada y cobros del día del gestor para el paquete
 * offline (secciones "cartera" y "cobros_hoy").
 *
 * Implementación por defecto: FuenteCarteraDispositivoNula (sin cartera) hasta que Créditos registre la suya:
 *   $this->app->bind(FuenteCarteraDispositivo::class, CarteraDispositivoCreditos::class);
 *
 * Contrato:
 *  - Solo créditos que el usuario opera HOY (rutas propias no suspendidas + coberturas de volante:
 *    ResolutorCoberturaRuta::rutasQueOperaHoy) o su cartera asignada; nunca otra.
 *  - PII mínima (ver ElementoCarteraDispositivo). Un crédito que sale de la cartera simplemente deja de
 *    devolverse: Sincronización envía la baja (revocación) y la reenvía hasta el acuse.
 *  - Datos de corte: incluir datoCorteEn; los saldos son referencia para el ticket provisional.
 */
#[Bind(FuenteCarteraDispositivoNula::class)]
interface FuenteCarteraDispositivo
{
    /**
     * @return iterable<ElementoCarteraDispositivo>
     */
    public function cartera(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable;

    /**
     * Cuotas exigibles (vencen hoy o vencidas) de la cartera, en la fecha de negocio de la empresa.
     *
     * @return iterable<CobroDelDiaDispositivo>
     */
    public function cobrosDelDia(User $gestor, Dispositivo $dispositivo, CarbonImmutable $instante): iterable;
}
