<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Reportes;

use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Reportes\Contratos\FuenteIngresosCobranzaLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Servicios\EquivalenciasLendus;
use App\Dominios\Reportes\Servicios\ResolutorCorte;
use App\Nucleo\Dinero\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Exportación compatible Lendus — Ingresos Cobranza (B.2) desde aplicaciones_pago.
 *
 * Una fila por pago (o reverso) × cuota × grupo de concepto:
 *  - PRINCIPAL: capital, interés ordinario, IVA, cargos (columnas en paralelo).
 *  - MORATORIOS: interés moratorio (columna Interés) + su IVA (Impuesto).
 *  - Seguros: una fila por código de seguro (Concepto = código del seguro, p. ej. COBERTURA SAVEHEARTS);
 *    el importe va en «Cargos calendario» y su IVA en «Impuesto».
 *  - EXCEDENTE: saldo a favor (columna Excedente).
 * Las aplicaciones a cuotas futuras (es_pago_adelantado) se reportan en «Pago adelantado» (Lendus) y no
 * en las columnas de concepto; el detalle por concepto sigue disponible en aplicaciones_pago.
 * Filas de reverso: importes negativos, Transacción REVERSO, en el corte en que se ejecutó el reverso.
 *
 * Rango: parámetro «corte» (uuid de corte de cobranza CERRADO → aplicaciones_pago.corte_id) o
 * «desde»/«hasta» (fecha de registro de la aplicación en la zona de la empresa). Lectura por lotes de
 * pagos desde $contexto->db() (réplica). Extras: ID movimiento (uuid del pago), ID cuota, UUID crédito,
 * Fecha valor, Registrado en, Corte, Extemporáneo, Gestor vigente, Gestor operativo, Canal, Folio pago.
 */
final class FuenteIngresosCobranzaLendusPagos implements FuenteIngresosCobranzaLendus
{
    private const LOTE_PAGOS = 500;

    private const COLUMNAS_PII = ['Nombre del cliente', 'Nombre Acreditado'];

    public function filas(ContextoReporte $contexto): iterable
    {
        $equivalencias = new EquivalenciasLendus($contexto);
        $ultimo = 0;
        do {
            $pagos = array_values($this->filtradas($contexto)->where('ap.pago_id', '>', $ultimo)
                ->select('ap.pago_id')->distinct()->orderBy('ap.pago_id')->limit(self::LOTE_PAGOS)
                ->pluck('ap.pago_id')->map(fn ($v) => (int) $v)->all());
            if ($pagos === []) {
                break;
            }
            $ultimo = (int) end($pagos);
            $aplicaciones = $this->detalle($contexto, $pagos);
            foreach ($this->agrupar($aplicaciones) as $grupo) {
                yield $this->fila($grupo, $contexto, $equivalencias);
            }
        } while (count($pagos) === self::LOTE_PAGOS);
    }

    public function contar(ContextoReporte $contexto): ?int
    {
        return null; // Se agrupa al leer: el número exacto de filas solo se conoce al recorrerlas.
    }

    private function filtradas(ContextoReporte $contexto): Builder
    {
        $q = $contexto->db()->table('aplicaciones_pago as ap')
            ->join('pagos as p', 'p.id', '=', 'ap.pago_id')
            ->where('ap.empresa_id', $contexto->empresaId);
        $corte = $contexto->parametro('corte');
        if (is_string($corte) && $corte !== '') {
            $q->where('ap.corte_id', ResolutorCorte::cerrado($contexto, $corte, 'cobranza')->id);
        } else {
            $zona = $contexto->zonaHoraria;
            $desde = $contexto->parametro('desde');
            $hasta = $contexto->parametro('hasta');
            if (is_string($desde) && $desde !== '') {
                $q->where('ap.registrado_en', '>=', CarbonImmutable::parse($desde, $zona)->startOfDay()->utc()->toIso8601String());
            }
            if (is_string($hasta) && $hasta !== '') {
                $q->where('ap.registrado_en', '<', CarbonImmutable::parse($hasta, $zona)->startOfDay()->addDay()->utc()->toIso8601String());
            }
        }
        if ($contexto->sucursales !== null) {
            $q->whereIn('p.sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales);
        }

        return $q;
    }

    /**
     * @param  list<int>  $pagos
     * @return Collection<int, stdClass>
     */
    private function detalle(ContextoReporte $contexto, array $pagos): Collection
    {
        return $this->filtradas($contexto)->whereIn('ap.pago_id', $pagos)
            ->join('creditos as c', 'c.id', '=', 'ap.credito_id')
            ->join('personas as pe', 'pe.id', '=', 'c.persona_id')
            ->leftJoin('clientes as cl', 'cl.id', '=', 'c.cliente_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'c.sucursal_id')
            ->leftJoin('nodos_operativos as n', 'n.id', '=', 'c.nodo_id')
            ->leftJoin('zonas as z', 'z.id', '=', 'c.zona_id')
            ->leftJoin('productos_crediticios as pr', 'pr.id', '=', 'c.producto_crediticio_id')
            ->leftJoin('cajas as cj', 'cj.id', '=', 'p.caja_id')
            ->leftJoin('cuentas_bancarias as cb', 'cb.id', '=', 'p.cuenta_bancaria_id')
            ->leftJoin('reversos_pago as rv', 'rv.id', '=', 'ap.reverso_pago_id')
            ->leftJoin('users as uo', 'uo.id', '=', 'p.operado_por')
            ->leftJoin('users as ur', 'ur.id', '=', 'rv.autorizado_por')
            ->leftJoin('users as gv', 'gv.id', '=', 'ap.gestor_vigente_id')
            ->leftJoin('users as go', 'go.id', '=', 'ap.gestor_operativo_id')
            ->leftJoin('users as pm', 'pm.id', '=', 'c.promotor_usuario_id')
            ->leftJoin('cortes as co', 'co.id', '=', 'ap.corte_id')
            ->orderBy('ap.pago_id')->orderByRaw('ap.reverso_pago_id NULLS FIRST')->orderBy('ap.id')
            ->get([
                'ap.id', 'ap.pago_id', 'ap.reverso_pago_id', 'ap.cuota_uuid', 'ap.numero_cuota', 'ap.fecha_cuota', 'ap.categoria',
                'ap.codigo_concepto', 'ap.monto', 'ap.clase_transaccion', 'ap.operacion', 'ap.es_pago_adelantado', 'ap.es_excedente',
                'ap.dias_vencido_cuota', 'ap.dias_atraso_contrato', 'ap.fecha_valor', 'ap.registrado_en',
                'p.uuid as pago_uuid', 'p.folio as pago_folio', 'p.estado as pago_estado', 'p.canal', 'p.extemporaneo', 'p.cobertura_id',
                'c.uuid as credito_uuid', 'c.numero_contrato', 'c.plazo', 'c.frecuencia', 'c.fecha_desembolso', 'c.fecha_vencimiento', 'c.monto as monto_credito',
                'pe.nombre_completo', 'cl.numero_cliente', 's.nombre as sucursal', 'n.codigo as nodo', 'z.nombre as zona', 'pr.clave as producto',
                'cj.codigo as caja', 'cb.alias as cuenta_bancaria', 'uo.name as operador', 'ur.name as autorizo_reverso',
                'gv.name as gestor_vigente', 'go.name as gestor_operativo', 'pm.name as promotor', 'co.uuid as corte_uuid',
            ]);
    }

    /**
     * @param  Collection<int, stdClass>  $aplicaciones
     * @return list<list<stdClass>>
     */
    private function agrupar(Collection $aplicaciones): array
    {
        $grupos = [];
        foreach ($aplicaciones as $a) {
            $clave = implode('|', [$a->pago_id, $a->reverso_pago_id ?? 0, $a->numero_cuota ?? 0, self::grupo($a)]);
            $grupos[$clave][] = $a;
        }

        return array_values($grupos);
    }

    private static function grupo(stdClass $a): string
    {
        $categoria = (string) $a->categoria;

        return match (true) {
            (bool) $a->es_excedente || $categoria === 'saldo_a_favor' => 'EXCEDENTE',
            in_array($categoria, ['interes_moratorio', 'iva_interes_moratorio'], true) => 'MORATORIOS',
            in_array($categoria, ['seguro', 'iva_seguro'], true) => mb_strtoupper((string) ($a->codigo_concepto ?? 'SEGURO')),
            default => 'PRINCIPAL',
        };
    }

    /**
     * @param  list<stdClass>  $grupo
     * @return array<string, mixed>
     */
    private function fila(array $grupo, ContextoReporte $contexto, EquivalenciasLendus $eq): array
    {
        $a = $grupo[0];
        $cero = Decimal::monto(0);
        $col = ['Capital' => $cero, 'Interés' => $cero, 'Impuesto' => $cero, 'Cargos de inicio' => $cero, 'Cargos calendario' => $cero,
            'Cargos vencimiento' => $cero, 'Cargos por evento' => $cero, 'Pago adelantado' => $cero, 'Excedente' => $cero];
        foreach ($grupo as $g) {
            $monto = Decimal::monto((string) $g->monto);
            $destino = match (true) {
                (bool) $g->es_excedente || $g->categoria === 'saldo_a_favor' => 'Excedente',
                (bool) $g->es_pago_adelantado => 'Pago adelantado',
                str_starts_with((string) $g->categoria, 'iva_') => 'Impuesto',
                $g->categoria === 'capital' => 'Capital',
                in_array($g->categoria, ['interes_ordinario', 'interes_moratorio'], true) => 'Interés',
                $g->categoria === 'cargo_inicial' => 'Cargos de inicio',
                in_array($g->categoria, ['cargo_calendario', 'seguro'], true) => 'Cargos calendario',
                $g->categoria === 'cargo_vencimiento' => 'Cargos vencimiento',
                default => 'Cargos por evento',
            };
            $col[$destino] = $col[$destino]->plus($monto);
        }
        $total = Decimal::sumar(array_values($col));
        $esReverso = $a->reverso_pago_id !== null;
        $estado = EstadoPago::tryFrom((string) $a->pago_estado);
        $nombre = is_string($a->nombre_completo) ? $a->nombre_completo : null;
        $registrado = CarbonImmutable::parse((string) $a->registrado_en)->setTimezone($contexto->zonaHoraria);

        $fila = [
            'Oficina' => $eq->traducir('oficina', $a->nodo ?? $a->sucursal),
            'Zona' => $a->zona,
            'Promotor' => $a->gestor_vigente ?? $a->promotor,
            'Cliente' => $a->numero_cliente,
            'Nombre del cliente' => $nombre,
            'Acreditado' => $a->numero_cliente,
            'Nombre Acreditado' => $nombre,
            'Contrato' => $a->numero_contrato,
            'Producto de crédito' => $eq->traducir('producto', $a->producto),
            'Número de pagos' => $a->plazo !== null ? (int) $a->plazo : null,
            'Periodicidad' => $eq->traducir('frecuencia', $a->frecuencia),
            'Fecha desembolso' => self::fecha($a->fecha_desembolso),
            'Fecha vencimiento' => self::fecha($a->fecha_vencimiento),
            'Monto desembolsado' => Decimal::texto((string) $a->monto_credito),
            'Cuenta / Caja' => $a->caja ?? $a->cuenta_bancaria,
            'Operación' => $eq->traducir('operacion', (string) $a->operacion),
            'Concepto' => $eq->traducir('concepto', self::grupo($a)),
            'Transacción' => $eq->traducir('clase_transaccion', (string) $a->clase_transaccion),
            'Fecha transacción' => self::fecha($a->fecha_valor),
            'Fecha cuota' => self::fecha($a->fecha_cuota),
            'Número cuota' => $a->numero_cuota !== null ? (int) $a->numero_cuota : null,
        ];
        foreach ($col as $clave => $valor) {
            $fila[$clave] = (string) $valor;
        }

        return self::pii($fila + [
            'Total' => (string) $total,
            'Días de atraso' => $a->dias_atraso_contrato !== null ? (int) $a->dias_atraso_contrato : null,
            'Usuario' => $esReverso ? ($a->autorizo_reverso ?? $a->operador) : $a->operador,
            'Dias vencidos pago' => $a->dias_vencido_cuota !== null ? max(0, (int) $a->dias_vencido_cuota) : null,
            'Estatus pago' => $eq->traducir('estado_pago', $estado?->etiquetaLendus() ?? (string) $a->pago_estado),
            'ID movimiento' => $a->pago_uuid,
            'ID cuota' => $a->cuota_uuid,
            'UUID crédito' => $a->credito_uuid,
            'Fecha valor' => self::fecha($a->fecha_valor),
            'Registrado en' => $registrado->format('Y-m-d H:i:s'),
            'Corte' => $a->corte_uuid,
            'Extemporáneo' => (bool) $a->extemporaneo ? 'SI' : 'NO',
            'Gestor vigente' => $a->gestor_vigente,
            'Gestor operativo' => $a->gestor_operativo,
            'Cobertura' => $a->cobertura_id !== null ? 'SI' : 'NO',
            'Canal' => $a->canal,
            'Folio pago' => $a->pago_folio,
        ], $contexto);
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return array<string, mixed>
     */
    private static function pii(array $fila, ContextoReporte $contexto): array
    {
        if (! $contexto->puedeVerPii) {
            foreach (self::COLUMNAS_PII as $columna) {
                if (is_string($fila[$columna]) && $fila[$columna] !== '') {
                    $largo = mb_strlen($fila[$columna]);
                    $fila[$columna] = $largo <= 4 ? '****' : str_repeat('*', $largo - 4).mb_substr($fila[$columna], -4);
                }
            }
        }

        return $fila;
    }

    private static function fecha(mixed $valor): ?string
    {
        return $valor === null ? null : substr((string) $valor, 0, 10);
    }
}
