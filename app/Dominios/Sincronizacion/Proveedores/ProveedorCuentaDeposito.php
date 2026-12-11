<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Servicios\ResolutorSucursalesOperativas;
use App\Dominios\Tesoreria\Servicios\ResolutorCuentaDeposito;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sección "cuenta_deposito": cuenta bancaria vigente DE LA EMPRESA donde depositan los clientes, por cada
 * sucursal en que el gestor opera (ResolutorCuentaDeposito::paraContexto, lectura en vivo). Es la cuenta de la
 * empresa (ADR 0007: se puede imprimir); la referencia de pago por crédito viaja en la cartera.
 * Si tesorería cambia la cuenta, el elemento cambia y se reenvía hasta el acuse.
 *
 * Clave: "sucursal:<uuid>".
 */
final class ProveedorCuentaDeposito extends ProveedorPorInstantanea
{
    public function __construct(
        private readonly ResolutorSucursalesOperativas $sucursales,
        private readonly ResolutorCuentaDeposito $resolutor,
    ) {}

    public function seccion(): string
    {
        return 'cuenta_deposito';
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        foreach ($this->sucursales->de($usuario, $instante) as $sucursalId) {
            $cuenta = $this->resolutor->paraContexto($sucursalId, null, $instante);
            if ($cuenta === null) {
                continue;
            }

            $uuid = (string) DB::table('sucursales')->where('id', $sucursalId)->value('uuid');
            $datos = $cuenta->aArreglo(true);
            unset($datos['referencia_pago'], $datos['datos_completos']);

            yield 'sucursal:'.$uuid => ['sucursal_uuid' => $uuid, ...$datos];
        }
    }
}
