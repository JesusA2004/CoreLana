<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\OpcionesPdf;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * PDF «Relación de gastos del periodo» agrupada por sucursal (equivalente mejorado del PDF de Lendus):
 * fecha, folio, empleado, categoría, concepto, estatus, medio y montos, con subtotales por sucursal y
 * total general. Los importes se suman con BigDecimal y llegan a la vista como cadena.
 */
final class GeneradorRelacionGastos
{
    public function __construct(
        private readonly ConsultasGastos $consultas,
        private readonly AlmacenDocumentos $almacen,
    ) {}

    /**
     * @param  list<int>|null  $sucursales
     * @return array<string, mixed>
     */
    public function datos(CarbonImmutable $desde, CarbonImmutable $hasta, ?array $sucursales = null): array
    {
        $grupos = [];
        $total = BigDecimal::zero()->toScale(2);
        $totalEmpresa = BigDecimal::zero()->toScale(2);
        $n = 0;
        foreach ($this->consultas->filasLendus($desde, $hasta, $sucursales) as $f) {
            $sucursal = (string) $f['Sucursal'];
            $grupos[$sucursal] ??= ['sucursal' => $sucursal, 'filas' => [], 'total' => BigDecimal::zero()->toScale(2), 'empresa' => BigDecimal::zero()->toScale(2)];
            $grupos[$sucursal]['filas'][] = [
                'fecha' => CarbonImmutable::createFromFormat('!Y-m-d', (string) $f['Fecha Creación'])?->format('d/m/Y'),
                'folio' => $f['Folio'],
                'empleado' => $f['Empleado'],
                'categoria' => $f['Categoría'],
                'concepto' => $f['Concepto'],
                'estatus' => $f['Estatus'],
                'medio' => str_replace('_', ' ', (string) $f['Medio de pago']),
                'total' => self::formato((string) $f['Monto Gasto']),
                'empresa' => self::formato((string) $f['Monto pagado empresa']),
            ];
            if ($f['Estatus'] !== 'CANCELADO') {
                $grupos[$sucursal]['total'] = $grupos[$sucursal]['total']->plus((string) $f['Monto Gasto']);
                $grupos[$sucursal]['empresa'] = $grupos[$sucursal]['empresa']->plus((string) $f['Monto pagado empresa']);
                $total = $total->plus((string) $f['Monto Gasto']);
                $totalEmpresa = $totalEmpresa->plus((string) $f['Monto pagado empresa']);
            }
            $n++;
        }

        return [
            'periodo' => ['desde' => $desde->format('d/m/Y'), 'hasta' => $hasta->format('d/m/Y')],
            'grupos' => array_values(array_map(fn (array $g) => [
                'sucursal' => $g['sucursal'], 'filas' => $g['filas'], 'gastos' => count($g['filas']),
                'total' => self::formato((string) $g['total']), 'empresa' => self::formato((string) $g['empresa']),
            ], $grupos)),
            'total' => self::formato((string) $total),
            'total_empresa' => self::formato((string) $totalEmpresa),
            'gastos' => $n,
        ];
    }

    /**
     * @param  list<int>|null  $sucursales
     */
    public function generar(CarbonImmutable $desde, CarbonImmutable $hasta, ?array $sucursales, User $usuario): DocumentoGenerado
    {
        $datos = EncabezadoDocumento::datos('Relación de gastos', null) + ['relacion' => $this->datos($desde, $hasta, $sucursales)];
        $ruta = AlmacenDocumentos::ruta('gastos', 'relaciones', $desde->format('Ymd').'-'.$hasta->format('Ymd').'-'.Str::uuid7().'.pdf');

        return $this->almacen->generar('relacion_gastos', 'pdf.gastos.relacion', $datos, new OpcionesPdf(horizontal: true), $ruta, null, $usuario->id);
    }

    private static function formato(string $monto): string
    {
        return self::miles(Decimal::texto($monto));
    }

    /** Separador de miles sin pasar por float. */
    private static function miles(string $monto): string
    {
        $negativo = str_starts_with($monto, '-');
        [$entero, $decimales] = explode('.', ltrim($monto, '-')) + [1 => '00'];
        $entero = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $entero);

        return ($negativo ? '-' : '').'$'.$entero.'.'.$decimales;
    }
}
