<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Parámetros por empresa (tabla `configuraciones`, clave `desembolsos.*`) con valores por omisión de la
 * plantilla contable (deben validarse con el contador):
 *
 *  - desembolsos.autorizacion_dual_desde (decimal): monto desde el cual se exigen dos autorizadores.
 *  - desembolsos.cuenta_cargo_inicial (texto, 4.2.02), desembolsos.cuenta_garantia_liquida (2.3.05),
 *    desembolsos.cuenta_otros_descuentos (2.3.05), desembolsos.cuenta_puente_refinanciamiento (2.3.05),
 *    desembolsos.cuenta_iva_trasladado (2.2.01), desembolsos.cuenta_bancos (1.1.02, si la cuenta bancaria
 *    no tiene cuenta contable).
 */
final class ConfiguracionDesembolsos
{
    public const CUENTAS_DEFECTO = [
        'cuenta_cargo_inicial' => '4.2.02',
        'cuenta_garantia_liquida' => '2.3.05',
        'cuenta_otros_descuentos' => '2.3.05',
        'cuenta_puente_refinanciamiento' => '2.3.05',
        'cuenta_iva_trasladado' => '2.2.01',
        'cuenta_bancos' => '1.1.02',
    ];

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public function dualDesde(): ?BigDecimal
    {
        $valor = $this->valor('desembolsos.autorizacion_dual_desde');

        return is_string($valor) || is_int($valor) ? Decimal::monto((string) $valor) : null;
    }

    public function cuenta(string $variable): string
    {
        $valor = $this->valor('desembolsos.'.$variable);

        return is_string($valor) && $valor !== '' ? $valor : (self::CUENTAS_DEFECTO[$variable] ?? throw new \InvalidArgumentException("Cuenta desconocida {$variable}"));
    }

    private function valor(string $clave): mixed
    {
        $crudo = DB::table('configuraciones')->where('empresa_id', $this->contexto->idRequerido())->where('clave', $clave)->value('valor');

        return $crudo === null ? null : json_decode((string) $crudo, true);
    }
}
