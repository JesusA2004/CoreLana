<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Enums\MomentoContableGasto;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;

/**
 * Configuración del dominio Gastos por empresa (tabla configuraciones de Organización):
 *
 * | Clave                              | Defecto | Uso |
 * |------------------------------------|---------|-----|
 * | gastos.momento_contable            | pago    | pago \| comprobacion (MomentoContableGasto) |
 * | gastos.cuenta_acreedor             | 2.3.05  | cuenta puente (contrapartida del egreso de caja) |
 * | gastos.cuenta_iva_acreditable      | 1.5.03  | IVA acreditable |
 * | gastos.cuenta_banco_por_omision    | 1.1.02  | si la cuenta bancaria no tiene cuenta contable |
 * | gastos.cuenta_gasto_por_omision    | 5.3.01  | si la categoría (ni sus ancestros) tiene cuenta |
 */
final class ConfiguracionGastos
{
    public function __construct(
        private readonly ServicioConfiguracion $configuracion,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function momentoContable(): MomentoContableGasto
    {
        $valor = $this->configuracion->obtener($this->contexto->idRequerido(), 'gastos.momento_contable', MomentoContableGasto::Pago->value);

        return MomentoContableGasto::tryFrom(is_string($valor) ? $valor : '') ?? MomentoContableGasto::Pago;
    }

    public function cuentaAcreedor(): string
    {
        return $this->texto('gastos.cuenta_acreedor', '2.3.05');
    }

    public function cuentaIvaAcreditable(): string
    {
        return $this->texto('gastos.cuenta_iva_acreditable', '1.5.03');
    }

    public function cuentaBancoPorOmision(): string
    {
        return $this->texto('gastos.cuenta_banco_por_omision', '1.1.02');
    }

    public function cuentaGastoPorOmision(): string
    {
        return $this->texto('gastos.cuenta_gasto_por_omision', '5.3.01');
    }

    /** Fecha de negocio de hoy en la zona horaria de la empresa. */
    public function hoy(): CarbonImmutable
    {
        $zona = (string) (Empresa::query()->whereKey($this->contexto->idRequerido())->value('zona_horaria') ?: config('app.timezone'));

        return CarbonImmutable::now($zona)->startOfDay();
    }

    private function texto(string $clave, string $defecto): string
    {
        $valor = $this->configuracion->obtener($this->contexto->idRequerido(), $clave, $defecto);

        return is_string($valor) && $valor !== '' ? $valor : $defecto;
    }
}
