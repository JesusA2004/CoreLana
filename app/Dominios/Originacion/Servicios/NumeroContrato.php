<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonInterface;

/**
 * Número de contrato: <PREFIJO_SUCURSAL 3 letras><YY><LETRA_FRECUENCIA><consecutivo>.
 *   - YY: año de formalización (generación del contrato) en la zona horaria de la empresa.
 *   - Letra: S semanal, C catorcenal, Q quincenal, M mensual, D diaria, B bimestral,
 *     T trimestral, U pago único/al vencimiento; extensiones E semestral, A anual.
 *     Configurable (config originacion.numero_contrato.letras_frecuencia) y con letra fija por
 *     producto (originacion.numero_contrato.letra_por_producto, por clave de producto).
 *   - Consecutivo SECUENCIAL por (sucursal, YY, letra) con Folios::siguiente('contrato',
 *     "{sucursal_id}:{YY}:{letra}") dentro de la transacción del contrato; 4 dígitos con ceros
 *     a la izquierda y crece a 5+ dígitos al pasar de 9999 (el CHECK acepta {4,}).
 *     Cambiar de año reinicia el consecutivo (otro ámbito).
 *   - Sin sucursales.prefijo_contrato la formalización falla con 422.
 */
final class NumeroContrato
{
    public const MAPA = [
        'semanal' => 'S',
        'catorcenal' => 'C',
        'quincenal' => 'Q',
        'mensual' => 'M',
        'diaria' => 'D',
        'bimestral' => 'B',
        'trimestral' => 'T',
        'pago_unico' => 'U',
        'semestral' => 'E',
        'anual' => 'A',
    ];

    public function __construct(private readonly Folios $folios, private readonly ContextoEmpresa $contexto) {}

    public function siguiente(Sucursal $sucursal, Frecuencia $frecuencia, ?ProductoCrediticio $producto, CarbonInterface $fecha): string
    {
        $prefijo = $sucursal->prefijo_contrato;
        if ($prefijo === null || preg_match('/^[A-Z]{3}$/', $prefijo) !== 1) {
            throw ErrorOriginacion::validacion(
                ['sucursal' => ["La sucursal {$sucursal->nombre} no tiene prefijo de contrato (prefijo_contrato) configurado."]],
                'No es posible formalizar el contrato: sucursal mal configurada.',
                'sucursal_sin_prefijo_contrato',
            );
        }

        $empresa = Empresa::query()->find($this->contexto->idRequerido());
        $zona = $empresa?->zona_horaria ?: (string) config('app.timezone');
        $yy = $fecha->copy()->setTimezone($zona)->format('y');
        $letra = self::letra($frecuencia, $producto);

        $consecutivo = $this->folios->siguiente('contrato', "{$sucursal->id}:{$yy}:{$letra}", '', 4);

        return $prefijo.$yy.$letra.$consecutivo;
    }

    public static function letra(Frecuencia $frecuencia, ?ProductoCrediticio $producto = null): string
    {
        /** @var array<string, string> $porProducto */
        $porProducto = (array) config('originacion.numero_contrato.letra_por_producto', []);
        /** @var array<string, string> $configuradas */
        $configuradas = (array) config('originacion.numero_contrato.letras_frecuencia', []);
        $letra = ($producto !== null ? ($porProducto[$producto->clave] ?? null) : null)
            ?? ($configuradas + self::MAPA)[$frecuencia->value] ?? null;

        if (! is_string($letra) || preg_match('/^[A-Z]$/', $letra) !== 1) {
            throw ErrorOriginacion::validacion(['frecuencia' => ["No hay letra de contrato configurada para la frecuencia {$frecuencia->value}."]]);
        }

        return $letra;
    }
}
