<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Número y CLABE enmascarados salvo que el controlador haya verificado
 * tesoreria.cuenta_bancaria.ver_completa (atributo de solicitud tesoreria.ver_completa).
 *
 * @mixin CuentaBancaria
 */
final class CuentaBancariaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $completa = (bool) $request->attributes->get('tesoreria.ver_completa', false);

        return [
            'uuid' => $this->uuid,
            'alias' => $this->alias,
            'titular' => $this->titular,
            'banco' => $this->relationLoaded('banco') ? new BancoRecurso($this->banco) : null,
            'numero_cuenta' => $completa ? $this->numero_cuenta_cifrado : $this->numeroEnmascarado(),
            'clabe' => $completa ? $this->clabe_cifrada : $this->clabeEnmascarada(),
            'datos_completos' => $completa,
            'moneda' => $this->moneda,
            'tipo' => $this->tipo->value,
            'estado' => $this->estado->value,
            'sucursal_uuid' => $this->relationLoaded('sucursal') ? $this->sucursal?->uuid : null,
            'cuenta_contable' => $this->relationLoaded('cuentaContable') && $this->cuentaContable !== null
                ? ['uuid' => $this->cuentaContable->uuid, 'codigo' => $this->cuentaContable->codigo, 'nombre' => $this->cuentaContable->nombre]
                : null,
            'saldo_apertura' => (string) $this->saldo_apertura,
            'fecha_apertura' => $this->fecha_apertura?->toDateString(),
            'integracion_configurada' => $this->credenciales_integracion_cifradas !== null,
        ];
    }
}
