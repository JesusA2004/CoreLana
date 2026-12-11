<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Reportes\Contratos\FuenteColocacionLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Servicios\EquivalenciasLendus;
use App\Dominios\Reportes\Servicios\ResolutorCorte;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * Exportación compatible Lendus — Colocación (B.1): una fila por desembolso ejecutado.
 *
 * Rango: parámetro «corte» (uuid de corte de CARTERA cerrado → desembolsos.corte_id, ADR 0005) o
 * «desde»/«hasta» sobre desembolsos.fecha_valor. Sucursales: $contexto->sucursales. Lectura por lotes de
 * 500 desembolsos (por id) desde $contexto->db() (réplica). Montos como cadena con 2 decimales.
 *
 * Origen de columnas no evidentes:
 *  - Cuota / Cuota cargos calendario / Cuota total / No. Pagos: primera versión de condiciones del crédito.
 *  - Interés / Impuesto / Adeudo Total: Σ conceptos_cuota del PRIMER calendario (plan original).
 *  - Apertura / Seguro: descontado al desembolso + financiado (condiciones aprobadas).
 *  - Garantia, Descuentos por refinanciamiento / subproductos / personalizados: columnas del desembolso.
 *  - Promotor / Coordinador: número de empleado del colaborador ligado al usuario (o id de usuario).
 *  - Autorizado por: quien aprobó el crédito (condiciones_aprobadas.aprobado_por).
 *  - Extemporáneo: el corte en que se reporta empieza después de la fecha valor (ADR 0005).
 * Columnas sin dato en el modelo actual (Distribuidor, Código empleador, Empleador, RECA, Financiamiento,
 * Linea de crédito, Actividad personalizada) se entregan vacías.
 * PII (nombres, teléfono, fecha de nacimiento) enmascarada si !$contexto->puedeVerPii.
 */
final class FuenteColocacionDesembolsos implements FuenteColocacionLendus
{
    private const LOTE = 500;

    public function filas(ContextoReporte $contexto): iterable
    {
        $eq = new EquivalenciasLendus($contexto);
        $ultimo = 0;
        do {
            $filas = $this->base($contexto)->where('d.id', '>', $ultimo)->orderBy('d.id')->limit(self::LOTE)->get($this->columnas());
            if ($filas->isEmpty()) {
                break;
            }
            $ultimo = (int) $filas->last()->id;
            $apoyo = $this->apoyo($contexto, $filas);
            foreach ($filas as $f) {
                yield $this->fila($f, $apoyo, $contexto, $eq);
            }
        } while ($filas->count() === self::LOTE);
    }

    public function contar(ContextoReporte $contexto): int
    {
        return $this->base($contexto)->count();
    }

    private function base(ContextoReporte $contexto): Builder
    {
        $q = $contexto->db()->table('desembolsos as d')
            ->join('creditos as c', 'c.id', '=', 'd.credito_id')
            ->where('d.empresa_id', $contexto->empresaId);
        $corte = $contexto->parametro('corte');
        if (is_string($corte) && $corte !== '') {
            $q->where('d.corte_id', ResolutorCorte::cerrado($contexto, $corte, 'cartera')->id);
        } else {
            $desde = $contexto->parametro('desde');
            $hasta = $contexto->parametro('hasta');
            if (is_string($desde) && $desde !== '') {
                $q->where('d.fecha_valor', '>=', $desde);
            }
            if (is_string($hasta) && $hasta !== '') {
                $q->where('d.fecha_valor', '<=', $hasta);
            }
        }
        if ($contexto->sucursales !== null) {
            $q->whereIn('d.sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales);
        }

        return $q;
    }

    /**
     * @return list<string>
     */
    private function columnas(): array
    {
        return [
            'd.id', 'd.uuid', 'd.folio', 'd.metodo', 'd.monto_credito', 'd.monto_neto_entregado', 'd.descuento_apertura', 'd.descuento_seguro',
            'd.descuento_subproductos', 'd.descuento_refinanciamiento', 'd.descuento_garantia_liquida', 'd.descuento_otros',
            'd.fecha_valor', 'd.dispersado_en', 'd.registrado_en', 'd.corte_id', 'd.referencia_bancaria', 'd.clave_rastreo', 'd.cuenta_bancaria_id',
            'c.id as credito_id', 'c.uuid as credito_uuid', 'c.numero_contrato', 'c.persona_id', 'c.cliente_id', 'c.sucursal_id', 'c.nodo_id', 'c.zona_id',
            'c.promotor_usuario_id', 'c.coordinador_usuario_id', 'c.grupo_id', 'c.ciclo', 'c.tipo_cliente', 'c.origen_credito', 'c.estado', 'c.subestatus',
            'c.tasa_anual', 'c.created_at as credito_creado', 'c.fecha_desembolso', 'c.fecha_primer_pago', 'c.fecha_vencimiento', 'c.plazo', 'c.frecuencia',
            'c.producto_crediticio_id', 'c.condiciones_aprobadas_id', 'c.solicitud_credito_id', 'c.comentario', 'c.etiquetas', 'c.adquisicion_bienes',
        ];
    }

    /**
     * Datos relacionados del lote, indexados por id (consultas por lote, sin N+1).
     *
     * @param  Collection<int, \stdClass>  $filas
     * @return array<string, array<int|string, mixed>>
     */
    private function apoyo(ContextoReporte $contexto, Collection $filas): array
    {
        $db = $contexto->db();
        $ids = fn (string $campo) => $filas->pluck($campo)->filter()->unique()->values()->all();
        $creditos = $ids('credito_id');
        $personas = $ids('persona_id');

        $porId = fn (string $tabla, array $valores, array $cols, string $llave = 'id') => $valores === [] ? [] : $db->table($tabla)->whereIn($llave, $valores)->get(array_merge([$llave], $cols))->keyBy($llave)->all();

        $usuarios = array_values(array_unique(array_merge($ids('promotor_usuario_id'), $ids('coordinador_usuario_id'))));
        $condiciones = $porId('condiciones_aprobadas', $ids('condiciones_aprobadas_id'), ['aprobado_por']);
        $aprobadores = array_values(array_unique(array_filter(array_map(fn ($c) => $c->aprobado_por, $condiciones))));
        $usuarios = array_values(array_unique(array_merge($usuarios, $aprobadores)));

        $versiones = $creditos === [] ? [] : $db->table('versiones_condiciones_credito')->whereIn('credito_id', $creditos)->where('numero', 1)
            ->get(['credito_id', 'cuota', 'cuota_cargos_calendario', 'cuota_total', 'numero_cuotas'])->keyBy('credito_id')->all();
        $plan = $creditos === [] ? [] : $db->table('conceptos_cuota as cc')
            ->join('cuotas as q', 'q.id', '=', 'cc.cuota_id')
            ->whereIn('cc.credito_id', $creditos)
            ->whereRaw('q.calendario_pago_id = (SELECT MIN(cp.id) FROM calendarios_pago cp WHERE cp.credito_id = cc.credito_id)')
            ->groupBy('cc.credito_id')
            ->selectRaw("cc.credito_id,
                COALESCE(SUM(cc.monto_programado) FILTER (WHERE cc.categoria = 'interes_ordinario'), 0) AS interes,
                COALESCE(SUM(cc.monto_programado) FILTER (WHERE cc.categoria LIKE 'iva\\_%'), 0) AS impuesto,
                COALESCE(SUM(cc.monto_programado), 0) AS adeudo")
            ->get()->keyBy('credito_id')->all();
        $financiados = $ids('condiciones_aprobadas_id') === [] ? [] : $db->table('conceptos_condiciones_aprobadas')
            ->whereIn('condiciones_aprobadas_id', $ids('condiciones_aprobadas_id'))->where('forma_cobro', 'financiado')
            ->groupBy('condiciones_aprobadas_id')
            ->selectRaw("condiciones_aprobadas_id,
                COALESCE(SUM(COALESCE(monto_inicial, 0) + COALESCE(iva_inicial, 0)) FILTER (WHERE tipo_concepto = 'seguro'), 0) AS seguro,
                COALESCE(SUM(COALESCE(monto_inicial, 0) + COALESCE(iva_inicial, 0)) FILTER (WHERE tipo_concepto = 'comision'), 0) AS apertura")
            ->get()->keyBy('condiciones_aprobadas_id')->all();
        $telefonos = [];
        if ($personas !== [] && $contexto->puedeVerPii) {
            foreach ($db->table('contactos')->whereIn('persona_id', $personas)->where('vigente', true)
                ->whereIn('tipo', ['celular', 'telefono', 'telefono_movil', 'telefono_fijo', 'movil'])
                ->orderBy('persona_id')->orderByDesc('principal')->orderBy('id')->get(['persona_id', 'valor_cifrado']) as $t) {
                $telefonos[$t->persona_id] ??= $t->valor_cifrado;
            }
        }
        $ines = [];
        if ($personas !== []) {
            foreach ($db->table('identificaciones')->whereIn('persona_id', $personas)
                ->where(fn (Builder $w) => $w->where('tipo', 'ilike', 'ine%')->orWhereIn('tipo', ['credencial_elector', 'identificacion_oficial']))
                ->orderBy('persona_id')->orderByDesc('principal')->orderByDesc('vigente_hasta')->get(['persona_id', 'vigente_hasta']) as $i) {
                $ines[$i->persona_id] ??= $i->vigente_hasta;
            }
        }
        $domicilios = [];
        if ($personas !== []) {
            foreach ($db->table('domicilios')->whereIn('persona_id', $personas)->where('vigente', true)
                ->orderBy('persona_id')->orderByRaw("CASE WHEN tipo = 'particular' THEN 0 ELSE 1 END")->orderByDesc('id')->get(['persona_id', 'municipio', 'estado']) as $dm) {
                $domicilios[$dm->persona_id] ??= $dm;
            }
        }
        $avales = [];
        $solicitudes = $ids('solicitud_credito_id');
        if ($solicitudes !== []) {
            foreach ($db->table('avales_solicitud as a')->join('personas as p', 'p.id', '=', 'a.persona_id')
                ->whereIn('a.solicitud_credito_id', $solicitudes)->where('a.vigente', true)->orderBy('a.id')
                ->get(['a.solicitud_credito_id', 'p.nombre_completo']) as $a) {
                $avales[$a->solicitud_credito_id][] = (string) $a->nombre_completo;
            }
        }
        $grupos = $porId('grupos_solidarios', $ids('grupo_id'), ['ciclo_actual', 'dia_reunion', 'hora_reunion']);
        $sexos = [];
        if ($ids('grupo_id') !== []) {
            foreach ($db->table('integrantes_grupo as ig')->join('personas_fisicas as pf', 'pf.persona_id', '=', 'ig.persona_id')
                ->whereIn('ig.grupo_solidario_id', $ids('grupo_id'))->whereNull('ig.fecha_baja')
                ->groupBy('ig.grupo_solidario_id')
                ->selectRaw("ig.grupo_solidario_id, COUNT(*) FILTER (WHERE pf.sexo IN ('H','hombre','masculino')) AS h, COUNT(*) FILTER (WHERE pf.sexo IN ('M','mujer','femenino')) AS m")
                ->get() as $g) {
                $sexos[$g->grupo_solidario_id] = $g;
            }
        }

        return [
            'personas' => $porId('personas', $personas, ['nombre_completo']),
            'fisicas' => $porId('personas_fisicas', $personas, ['fecha_nacimiento', 'actividad_economica', 'ocupacion'], 'persona_id'),
            'clientes' => $porId('clientes', $ids('cliente_id'), ['numero_cliente', 'ciclo']),
            'sucursales' => $porId('sucursales', $ids('sucursal_id'), ['nombre', 'codigo']),
            'nodos' => $porId('nodos_operativos', $ids('nodo_id'), ['nombre', 'codigo']),
            'zonas' => $porId('zonas', $ids('zona_id'), ['nombre']),
            'productos' => $porId('productos_crediticios', $ids('producto_crediticio_id'), ['clave', 'tipo']),
            'usuarios' => $porId('users', $usuarios, ['name']),
            'empleados' => $usuarios === [] ? [] : $db->table('colaboradores')->whereIn('usuario_id', $usuarios)->whereNotNull('numero_empleado')->pluck('numero_empleado', 'usuario_id')->all(),
            'solicitudes' => $porId('solicitudes_credito', $solicitudes, ['medio_divulgacion', 'canal']),
            'cuentas' => $porId('cuentas_bancarias', $ids('cuenta_bancaria_id'), ['alias', 'clabe_ultimos4', 'numero_cuenta_ultimos4']),
            'cortes' => $porId('cortes', $ids('corte_id'), ['uuid', 'desde']),
            'condiciones' => $condiciones,
            'versiones' => $versiones,
            'plan' => $plan,
            'financiados' => $financiados,
            'telefonos' => $telefonos,
            'ines' => $ines,
            'domicilios' => $domicilios,
            'avales' => $avales,
            'grupos' => $grupos,
            'sexos' => $sexos,
        ];
    }

    /**
     * @param  array<string, array<int|string, mixed>>  $a
     * @return array<string, mixed>
     */
    private function fila(\stdClass $f, array $a, ContextoReporte $contexto, EquivalenciasLendus $eq): array
    {
        $persona = $a['personas'][$f->persona_id] ?? null;
        $fisica = $a['fisicas'][$f->persona_id] ?? null;
        $cliente = $a['clientes'][$f->cliente_id] ?? null;
        $nodo = $f->nodo_id !== null ? ($a['nodos'][$f->nodo_id] ?? null) : null;
        $sucursal = $a['sucursales'][$f->sucursal_id] ?? null;
        $producto = $a['productos'][$f->producto_crediticio_id] ?? null;
        $version = $a['versiones'][$f->credito_id] ?? null;
        $plan = $a['plan'][$f->credito_id] ?? null;
        $financiado = $a['financiados'][$f->condiciones_aprobadas_id] ?? null;
        $grupo = $f->grupo_id !== null ? ($a['grupos'][$f->grupo_id] ?? null) : null;
        $sexo = $f->grupo_id !== null ? ($a['sexos'][$f->grupo_id] ?? null) : null;
        $domicilio = $a['domicilios'][$f->persona_id] ?? null;
        $solicitud = $a['solicitudes'][$f->solicitud_credito_id] ?? null;
        $cuenta = $f->cuenta_bancaria_id !== null ? ($a['cuentas'][$f->cuenta_bancaria_id] ?? null) : null;
        $corte = $f->corte_id !== null ? ($a['cortes'][$f->corte_id] ?? null) : null;
        $condiciones = $a['condiciones'][$f->condiciones_aprobadas_id] ?? null;
        $usuario = fn (?int $id) => $id !== null ? ($a['usuarios'][$id]->name ?? null) : null;
        $clave = fn (?int $id) => $id !== null ? (string) ($a['empleados'][$id] ?? $id) : null;
        $m = fn (mixed $v) => Decimal::texto(Decimal::monto((string) ($v ?? '0')));

        $nombre = $persona !== null ? (string) $persona->nombre_completo : null;
        $metodo = MetodoDesembolso::tryFrom((string) $f->metodo);
        $cuota = Decimal::monto((string) ($version->cuota ?? '0'));
        $cargosCalendario = Decimal::monto((string) ($version->cuota_cargos_calendario ?? '0'));
        $cuotaTotal = $version !== null && $version->cuota_total !== null ? Decimal::monto((string) $version->cuota_total) : $cuota->plus($cargosCalendario);
        $monto = Decimal::monto((string) $f->monto_credito);
        $porMil = $monto->isPositive() ? $cuotaTotal->multipliedBy(1000)->dividedBy($monto, 4, RoundingMode::HalfUp) : Decimal::cero();
        $telefono = isset($a['telefonos'][$f->persona_id]) ? self::descifrar((string) $a['telefonos'][$f->persona_id]) : null;
        $ciclo = $f->ciclo !== null ? (int) $f->ciclo : null;
        $etiquetas = is_string($f->etiquetas) ? json_decode($f->etiquetas, true) : null;
        $registrado = CarbonImmutable::parse((string) $f->registrado_en)->setTimezone($contexto->zonaHoraria);
        $extemporaneo = $corte !== null && $corte->desde !== null && substr((string) $corte->desde, 0, 10) > substr((string) $f->fecha_valor, 0, 10);

        $fila = [
            'Cliente' => $cliente?->numero_cliente,
            'Nombre del cliente' => $nombre,
            'Acreditado' => $cliente?->numero_cliente,
            'Nombre acreditado' => $nombre,
            'Fecha de nacimiento' => $fisica !== null && $fisica->fecha_nacimiento !== null ? CarbonImmutable::parse((string) $fisica->fecha_nacimiento)->format('d/m/Y') : null,
            'Teléfono' => $telefono,
            'Actitividad económica' => $fisica?->actividad_economica,
            'Actitividad económica personalizada' => null,
            'Ocupación' => $fisica?->ocupacion,
            'Vigencia INE' => isset($a['ines'][$f->persona_id]) ? substr((string) $a['ines'][$f->persona_id], 0, 10) : null,
            'Ciclo acreditado' => $ciclo !== null ? (string) $ciclo : ($cliente?->ciclo !== null ? (string) $cliente->ciclo : null),
            'Municipio' => $domicilio?->municipio,
            'Estado' => $domicilio?->estado,
            'Avales' => isset($a['avales'][$f->solicitud_credito_id]) ? implode(', ', $a['avales'][$f->solicitud_credito_id]) : null,
            'H' => $sexo !== null ? (int) $sexo->h : null,
            'M' => $sexo !== null ? (int) $sexo->m : null,
            'Oficina' => $eq->traducir('oficina', $nodo->nombre ?? $sucursal?->nombre),
            'Zona' => $f->zona_id !== null ? ($a['zonas'][$f->zona_id]->nombre ?? null) : null,
            'Coordinador' => $clave($f->coordinador_usuario_id !== null ? (int) $f->coordinador_usuario_id : null),
            'Nombre coordinador' => $usuario($f->coordinador_usuario_id !== null ? (int) $f->coordinador_usuario_id : null),
            'Promotor' => $clave($f->promotor_usuario_id !== null ? (int) $f->promotor_usuario_id : null),
            'Nombre promotor' => $usuario($f->promotor_usuario_id !== null ? (int) $f->promotor_usuario_id : null),
            'Distribuidor' => null,
            'Tipo cliente' => $eq->traducir('tipo_cliente', $f->tipo_cliente !== null ? mb_strtoupper((string) $f->tipo_cliente) : null),
            'Tipo crédito' => $producto !== null ? mb_strtoupper((string) $producto->tipo) : null,
            'Producto de crédito' => $eq->traducir('producto', $producto?->clave),
            'Financiamiento' => null,
            'Linea de crédito' => null,
            'Código empleador' => null,
            'Empleador' => null,
            'RECA' => null,
            'Origen crédito' => $eq->traducir('origen_credito', self::origenLendus((string) $f->origen_credito)),
            'Concepto banco' => $f->clave_rastreo ?? $f->referencia_bancaria,
            'Cuenta banco' => $cuenta !== null ? trim($cuenta->alias.' '.($cuenta->clabe_ultimos4 !== null ? '****'.$cuenta->clabe_ultimos4 : '')) : null,
            'Contrato' => $f->numero_contrato,
            'Estatus' => $eq->traducir('estado_credito', mb_strtoupper((string) $f->estado)),
            'Substatus' => $f->subestatus,
            'Ciclo' => $grupo !== null && $grupo->ciclo_actual !== null ? (int) $grupo->ciclo_actual : $ciclo,
            'Hora reunión' => $grupo?->hora_reunion !== null ? substr((string) $grupo->hora_reunion, 0, 5) : null,
            'Día reunión' => $grupo?->dia_reunion !== null ? mb_strtoupper((string) $grupo->dia_reunion) : null,
            'Tasa anual' => (string) Decimal::de((string) $f->tasa_anual)->strippedOfTrailingZeros(),
            'Fecha creación' => CarbonImmutable::parse((string) $f->credito_creado)->setTimezone($contexto->zonaHoraria)->format('d/m/Y H:i'),
            'Fecha desembolso' => self::fecha($f->fecha_desembolso ?? $f->fecha_valor),
            'Fecha primer pago' => self::fecha($f->fecha_primer_pago),
            'Fecha vencimiento' => self::fecha($f->fecha_vencimiento),
            'No. Pagos' => $version !== null ? (int) $version->numero_cuotas : (int) $f->plazo,
            'Periodicidad' => $eq->traducir('frecuencia', self::periodicidad((string) $f->frecuencia)),
            'Renovados' => in_array($f->origen_credito, ['renovacion', 'refinanciamiento'], true) ? 1 : 0,
            'Nuevos' => $ciclo === 1 || $f->tipo_cliente === 'nuevo' ? 1 : 0,
            'Cuota' => Decimal::texto($cuota),
            'Cuota cargos calendario' => Decimal::texto($cargosCalendario),
            'Cuota total' => Decimal::texto($cuotaTotal),
            'Pago por cada mil' => (string) $porMil,
            'Monto desembolsado' => $m($f->monto_credito),
            '$ Desembolsado' => $m($f->monto_neto_entregado),
            'Interés' => $m($plan->interes ?? '0'),
            'Impuesto' => $m($plan->impuesto ?? '0'),
            'Adeudo Total' => $m($plan->adeudo ?? '0'),
            'Garantia' => $m($f->descuento_garantia_liquida),
            'Seguro' => Decimal::texto(Decimal::monto((string) $f->descuento_seguro)->plus(Decimal::monto((string) ($financiado->seguro ?? '0')))),
            'Apertura' => Decimal::texto(Decimal::monto((string) $f->descuento_apertura)->plus(Decimal::monto((string) ($financiado->apertura ?? '0')))),
            'Descuentos por refinanciamiento' => $m($f->descuento_refinanciamiento),
            'Descuentos por subproductos' => $m($f->descuento_subproductos),
            'Descuentos personalizados' => $m($f->descuento_otros),
            'Autorizado por' => $usuario($condiciones?->aprobado_por !== null ? (int) $condiciones->aprobado_por : null),
            'Comentario' => $f->comentario,
            'Etiquetas de contrato' => is_array($etiquetas) && $etiquetas !== [] ? implode(', ', array_map('strval', $etiquetas)) : null,
            'Código medio de divulgación' => $solicitud?->medio_divulgacion,
            'Medio de divulgación' => $solicitud?->canal,
            'Adquisición de bienes' => (bool) $f->adquisicion_bienes ? 'SI' : 'NO',
            'Método de desembolso' => $eq->traducir('metodo_desembolso', $metodo?->etiquetaLendus() ?? (string) $f->metodo),
            'Dispersado' => 'SI',
            'Fecha dispersión' => CarbonImmutable::parse((string) $f->dispersado_en)->setTimezone($contexto->zonaHoraria)->toDateString(),
            'UUID crédito' => $f->credito_uuid,
            'Fecha valor' => self::fecha($f->fecha_valor),
            'Registrado en' => $registrado->format('Y-m-d H:i:s'),
            'Corte' => $corte?->uuid,
            'Extemporáneo' => $extemporaneo ? 'SI' : 'NO',
        ];

        return $contexto->puedeVerPii ? $fila : self::enmascarar($fila);
    }

    public static function origenLendus(string $origen): string
    {
        return match ($origen) {
            'refinanciamiento' => 'REFINANCIAMIENTO',
            'reestructura' => 'REESTRUCTURACION',
            'unificacion' => 'UNIFICACION',
            default => 'DESEMBOLSO',
        };
    }

    public static function periodicidad(string $frecuencia): string
    {
        return match ($frecuencia) {
            'diaria' => 'DIARIO',
            default => mb_strtoupper($frecuencia),
        };
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return array<string, mixed>
     */
    private static function enmascarar(array $fila): array
    {
        foreach (['Nombre del cliente', 'Nombre acreditado', 'Avales'] as $c) {
            if (is_string($fila[$c]) && $fila[$c] !== '') {
                $largo = mb_strlen($fila[$c]);
                $fila[$c] = $largo <= 4 ? '****' : str_repeat('*', $largo - 4).mb_substr($fila[$c], -4);
            }
        }
        $fila['Fecha de nacimiento'] = $fila['Fecha de nacimiento'] !== null ? '**/**/****' : null;
        $fila['Teléfono'] = null;

        return $fila;
    }

    private static function descifrar(string $valor): ?string
    {
        try {
            return Crypt::decryptString($valor);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function fecha(mixed $valor): ?string
    {
        return $valor === null ? null : substr((string) $valor, 0, 10);
    }
}
