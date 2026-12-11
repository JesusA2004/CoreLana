<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ResolutorCorte;
use Illuminate\Database\Query\Builder;

/**
 * Cartera de un corte CERRADO leída de snapshots_cartera (reproducible: siempre el mismo resultado).
 * Personalizable: agrupar por oficina, gestor, producto o bucket con subtotales (cuadre global = Σ grupos).
 */
final class CarteraCorte extends DefinicionReporteBase
{
    private const ORDEN = [
        'oficina' => 'sc.oficina', 'nombre_gestor_cobranza' => 'sc.nombre_gestor_cobranza', 'producto_credito' => 'sc.producto_credito',
        'bucket' => 'sc.bucket', 'contrato' => 'sc.contrato', 'dias_vencido' => 'sc.dias_vencido', 'saldo_capital' => 'sc.saldo_capital',
        'estatus' => 'sc.estatus',
    ];

    public function clave(): string
    {
        return 'cartera_corte';
    }

    public function nombre(): string
    {
        return 'Cartera por corte';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_CARTERA_CORTE;
    }

    public function reglas(): array
    {
        return ['corte' => ['required', 'uuid']];
    }

    public function columnas(): array
    {
        return [
            new Columna('contrato', 'Contrato', T::Codigo), new Columna('nombre_cliente', 'Cliente'), new Columna('oficina', 'Oficina'),
            new Columna('nombre_gestor_cobranza', 'Gestor'), new Columna('producto_credito', 'Producto', T::Codigo),
            new Columna('estatus', 'Estatus', T::Codigo), new Columna('bucket', 'Bucket', T::Codigo), new Columna('dias_vencido', 'Días vencido', T::Entero, false),
            new Columna('saldo_capital', 'Saldo capital', T::Monto), new Columna('saldo_actual', 'Saldo actual', T::Monto),
            new Columna('total_atrasado', 'Total atrasado', T::Monto), new Columna('cartera_vencida', 'Cartera vencida', T::Monto),
        ];
    }

    public function ordenables(): array
    {
        return array_keys(self::ORDEN);
    }

    public function contar(ContextoReporte $contexto): int
    {
        $corte = ResolutorCorte::cerrado($contexto, (string) $contexto->parametro('corte'));

        return $this->consulta($contexto, $corte->id, $corte->fecha_corte)->count();
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $corte = ResolutorCorte::cerrado($contexto, (string) $contexto->parametro('corte'));
        $q = $this->ordenar($this->consulta($contexto, $corte->id, $corte->fecha_corte)->select(array_map(fn (string $c) => 'sc.'.$c, array_keys(self::columnasSql()))), $contexto, self::ORDEN, 'sc.id');
        foreach ($this->cursorServidor($contexto->db(), $q) as $f) {
            $fila = (array) $f;
            foreach (['saldo_capital', 'saldo_actual', 'total_atrasado', 'cartera_vencida'] as $m) {
                $fila[$m] = (string) $fila[$m];
            }

            yield $fila;
        }
    }

    /**
     * @return array<string, true>
     */
    private static function columnasSql(): array
    {
        return array_fill_keys(['contrato', 'nombre_cliente', 'oficina', 'nombre_gestor_cobranza', 'producto_credito', 'estatus', 'bucket', 'dias_vencido', 'saldo_capital', 'saldo_actual', 'total_atrasado', 'cartera_vencida'], true);
    }

    private function consulta(ContextoReporte $contexto, int $corteId, string $fecha): Builder
    {
        return $contexto->db()->table('snapshots_cartera as sc')
            ->where('sc.empresa_id', $contexto->empresaId)
            ->where('sc.corte_id', $corteId)
            ->where('sc.fecha_corte', $fecha)
            ->when($contexto->sucursales !== null, fn ($q) => $q->whereIn('sc.sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales));
    }
}
