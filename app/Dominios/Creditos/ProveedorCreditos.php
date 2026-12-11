<?php

declare(strict_types=1);

namespace App\Dominios\Creditos;

use App\Dominios\Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio;
use App\Dominios\Creditos\Consultas\ContextoCreditoDepositoCreditos;
use App\Dominios\Creditos\Consultas\CuotasParaRecordatorioCreditos;
use App\Dominios\Creditos\Consultas\ExposicionClienteCreditos;
use App\Dominios\Originacion\Contratos\ConsultaExposicionCliente;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use App\Dominios\Tesoreria\Contratos\ContextoCreditoDeposito;
use Illuminate\Support\ServiceProvider;

/**
 * Registra las implementaciones de Créditos de los contratos que otros dominios declararon con
 * #[Bind(Nulo)] (el bind explícito tiene prioridad).
 */
final class ProveedorCreditos extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ContextoCreditoDeposito::class, ContextoCreditoDepositoCreditos::class);
        $this->app->bind(ConsultaCuotasParaRecordatorio::class, CuotasParaRecordatorioCreditos::class);
        $this->app->bind(ConsultaExposicionCliente::class, ExposicionClienteCreditos::class);
        $this->app->bind(ConsultaCreditosCliente::class, ExposicionClienteCreditos::class);
    }
}
