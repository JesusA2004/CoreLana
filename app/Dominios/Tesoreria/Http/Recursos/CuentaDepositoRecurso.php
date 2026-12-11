<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Modelos\CuentaDepositoCliente;
use App\Dominios\Tesoreria\Servicios\ResolutorCuentaDeposito;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CuentaDepositoCliente */
final class CuentaDepositoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $completa = (bool) $request->attributes->get('tesoreria.ver_completa', false);
        /** @var CuentaDepositoCliente $config */
        $config = $this->resource;

        return ResolutorCuentaDeposito::resolver($config)->aArreglo($completa) + [
            'uuid' => $config->uuid,
            'vigente' => $config->vigenteEn(CarbonImmutable::now()),
            'motivo_cierre' => $config->motivo_cierre,
            'creada_en' => $config->created_at?->toIso8601String(),
        ];
    }
}
