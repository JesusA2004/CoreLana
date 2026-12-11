<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Nucleo\Tenancy\ContextoEmpresa;

/**
 * Marca y leyendas configurables por empresa para los documentos de Pagos (tabla configuraciones):
 *  - marca.logo_data_uri          data:image/png;base64,... (en línea: el PDF no carga recursos externos)
 *  - marca.color_primario         #RRGGBB (por omisión #0f4c81)
 *  - pagos.recibo.leyendas        lista de textos al pie del recibo
 *  - pagos.estado_cuenta.leyendas lista (CONDUSEF / UNE / aclaraciones)
 *  - pagos.une.datos              texto de contacto de la Unidad Especializada de Atención a Usuarios
 */
final class MarcaEmpresa
{
    public const LEYENDAS_RECIBO = [
        'Este recibo es el comprobante oficial de su pago. Conserve este documento.',
        'Valide la autenticidad de este recibo escaneando el código QR.',
    ];

    public const LEYENDAS_ESTADO_CUENTA = [
        'Para aclaraciones o quejas acuda a la Unidad Especializada de Atención a Usuarios (UNE) de la entidad. [Configurar datos de contacto de la UNE]',
        'Comisión Nacional para la Protección y Defensa de los Usuarios de Servicios Financieros (CONDUSEF): 55 5340 0999 y 800 999 8080, www.condusef.gob.mx. [Leyenda configurable]',
        'Si no está de acuerdo con los movimientos de este estado de cuenta, cuenta con 90 días naturales a partir de la fecha de corte para presentar su aclaración.',
    ];

    public function __construct(
        private readonly ServicioConfiguracion $configuracion,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /** @return array{logo: string|null, color: string} */
    public function marca(): array
    {
        $empresaId = $this->contexto->idRequerido();
        $logo = $this->configuracion->obtener($empresaId, 'marca.logo_data_uri');
        $color = $this->configuracion->obtener($empresaId, 'marca.color_primario');

        return [
            'logo' => is_string($logo) && str_starts_with($logo, 'data:image/') ? $logo : null,
            'color' => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? $color : '#0f4c81',
        ];
    }

    /**
     * @param  list<string>  $defecto
     * @return list<string>
     */
    public function leyendas(string $clave, array $defecto): array
    {
        $valor = $this->configuracion->obtener($this->contexto->idRequerido(), $clave);
        if (! is_array($valor)) {
            return $defecto;
        }

        return array_values(array_map('strval', array_filter($valor, 'is_scalar')));
    }

    public function texto(string $clave): ?string
    {
        $valor = $this->configuracion->obtener($this->contexto->idRequerido(), $clave);

        return is_string($valor) && $valor !== '' ? $valor : null;
    }
}
