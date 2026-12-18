<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Procesadores;

use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Creditos\Datos\DatosCreditoMigrado;
use App\Dominios\Creditos\Datos\DatosCuotaMigrada;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ServicioCreditoMigrado;
use App\Dominios\Migracion\Acciones\InstalarReglaContableMigracion;
use App\Dominios\Migracion\Enums\EstadoFila;
use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Excepciones\ErrorMigracion;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Servicios\Normalizador;
use App\Dominios\Migracion\Servicios\PersonasMigracion;
use App\Dominios\Migracion\Servicios\Plantillas;
use App\Dominios\Migracion\Servicios\ResolutorMapeos;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Enums\EstadoCliente;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cartera: Analítico de saldos de Lendus al corte (una fila por contrato, tipo «credito») + calendario
 * remanente (una fila por cuota pendiente, tipo «cuota»). Crea personas/clientes (dedupe por hash de
 * CURP/RFC) y créditos vigentes/vencidos con ServicioCreditoMigrado; asigna la cartera al gestor.
 * Póliza de apertura única por lote y conciliación al centavo. Ver docs/migracion.md.
 */
final class ProcesadorCartera extends BaseProcesador
{
    public function __construct(
        private readonly PersonasMigracion $personas,
        private readonly ServicioCreditoMigrado $creditos,
        private readonly GestionarRoles $roles,
        private readonly MotorContabilizacion $motor,
        private readonly InstalarReglaContableMigracion $regla,
        private readonly Outbox $outbox,
    ) {}

    public function tipoPrincipal(): string
    {
        return 'credito';
    }

    public function validar(LoteMigracion $lote, ResolutorMapeos $mapeos): void
    {
        $corte = $lote->fecha_corte ?? throw new ErrorMigracion('sin_fecha_corte', 'El lote de cartera requiere fecha de corte.');
        $duplicados = FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'credito')->whereNotNull('clave')
            ->groupBy('clave')->havingRaw('count(*) > 1')->pluck('clave')->all();
        $contratos = FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'credito')->whereNotNull('clave')->distinct()->pluck('clave')->all();
        /** @var array<string, array{nombre: string, fila: int}> $identidades clave_persona → primer nombre visto */
        $identidades = [];

        // Cuotas sin crédito en el archivo de saldos.
        foreach (FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'cuota')
            ->where(fn ($q) => $q->whereNull('clave')->orWhereNotIn('clave', $contratos))->lazyById(500) as $huerfana) {
            $err = [];
            self::nota($err, 'contrato', 'cuota_sin_credito', 'La cuota no corresponde a ningún contrato del archivo de saldos.');
            $this->guardar($huerfana, ['contrato' => $huerfana->clave], $err, []);
        }

        foreach ($this->filas($lote, 'credito') as $fila) {
            $d = $fila->datos;
            $err = [];
            $adv = [];
            $n = ['contrato' => $fila->clave, 'cliente' => Normalizador::codigo($d['cliente'] ?? null)];
            if ($fila->clave === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9\/_.-]{0,19}$/', $fila->clave) !== 1) {
                self::nota($err, 'contrato', 'contrato_invalido', 'Número de contrato vacío o inválido (máx. 20 caracteres alfanuméricos).');
            } elseif (in_array($fila->clave, $duplicados, true)) {
                self::nota($err, 'contrato', 'contrato_duplicado', 'El contrato aparece más de una vez en el archivo.');
            } elseif (Credito::query()->where('numero_contrato', $fila->clave)->where('estado', '<>', EstadoCredito::Cancelado->value)->exists()) {
                self::nota($err, 'contrato', 'contrato_existente', 'El contrato ya existe en CoreLana.');
            }
            if ($n['cliente'] === null) {
                self::nota($err, 'cliente', 'requerido', 'Falta el número de cliente.');
            }
            foreach (['nombres' => 'Nombre(s)', 'apellido_paterno' => 'Apellido paterno'] as $campo => $etiqueta) {
                if (($d[$campo] ?? null) === null) {
                    self::nota($err, $campo, 'requerido', "Falta {$etiqueta}.");
                }
            }

            // Catálogos.
            $n['sucursal_id'] = $mapeos->id(TipoMapeo::Sucursal, $d['oficina'] ?? null);
            $n['version_producto_id'] = $mapeos->id(TipoMapeo::Producto, $d['producto'] ?? null);
            $frecuencia = $mapeos->frecuencia($d['periodicidad'] ?? null);
            $n['frecuencia'] = $frecuencia?->value;
            $n['estatus'] = $mapeos->valor(TipoMapeo::Estatus, $d['estatus'] ?? null);
            $n['promotor_usuario_id'] = $mapeos->id(TipoMapeo::Usuario, $d['promotor'] ?? null);
            $n['gestor_usuario_id'] = $mapeos->id(TipoMapeo::Usuario, $d['gestor'] ?? null);
            $faltan = [
                'oficina' => [$n['sucursal_id'], 'sucursal_sin_mapeo', 'La oficina no tiene sucursal mapeada'],
                'producto' => [$n['version_producto_id'], 'producto_sin_mapeo', 'El producto no tiene versión de producto mapeada'],
                'periodicidad' => [$n['frecuencia'], 'frecuencia_sin_mapeo', 'Periodicidad desconocida'],
                'estatus' => [$n['estatus'], 'estatus_no_migrable', 'Solo se migran contratos VIGENTE o VENCIDO'],
                'promotor' => [$n['promotor_usuario_id'], 'promotor_sin_mapeo', 'El promotor no tiene usuario mapeado'],
                'gestor' => [$n['gestor_usuario_id'], 'gestor_sin_mapeo', 'El gestor de cobranza no tiene usuario mapeado'],
            ];
            foreach ($faltan as $campo => [$valor, $codigo, $mensaje]) {
                if ($valor === null) {
                    self::nota($err, $campo, $codigo, $mensaje.' ('.($d[$campo] ?? 'vacío').').');
                }
            }
            /** @var VersionProducto|null $vp */
            $vp = $n['version_producto_id'] !== null ? VersionProducto::query()->find($n['version_producto_id']) : null;
            if ($vp !== null && $frecuencia !== null && $vp->frecuencias !== [] && ! in_array($frecuencia->value, $vp->frecuencias, true)) {
                self::nota($adv, 'periodicidad', 'frecuencia_fuera_de_producto', "La versión de producto no ofrece la frecuencia {$frecuencia->value}.");
            }

            // Condiciones.
            [$tasa, $porc] = Normalizador::tasa($d['tasa_anual'] ?? null);
            $n['tasa_anual'] = $tasa;
            if ($tasa === null) {
                self::nota($err, 'tasa_anual', 'formato', 'Tasa anual inválida.');
            } elseif ($porc) {
                self::nota($adv, 'tasa_anual', 'tasa_porcentaje', 'La tasa anual venía como porcentaje y se convirtió a fracción.');
            }
            [$tasaMora, $porcMora] = Normalizador::tasa($d['tasa_moratoria'] ?? null);
            if ($tasaMora === null && ($d['tasa_moratoria'] ?? null) !== null) {
                self::nota($err, 'tasa_moratoria', 'formato', 'Tasa moratoria inválida.');
            }
            if ($tasaMora === null && $vp !== null) {
                $tasaMora = $vp->tasa_moratoria_anual !== null ? (string) $vp->tasa_moratoria_anual
                    : ($vp->factor_moratorio !== null && $tasa !== null ? (string) Decimal::tasa($vp->factor_moratorio->multipliedBy($tasa)) : '0');
                self::nota($adv, 'tasa_moratoria', 'tasa_moratoria_producto', 'Sin tasa moratoria en el archivo: se usa la del producto.');
            }
            $n['tasa_moratoria'] = $tasaMora;
            if ($porcMora) {
                self::nota($adv, 'tasa_moratoria', 'tasa_porcentaje', 'La tasa moratoria venía como porcentaje y se convirtió a fracción.');
            }
            foreach (['fecha_desembolso' => true, 'fecha_primer_pago' => false, 'fecha_vencimiento' => false] as $campo => $obligatoria) {
                $n[$campo] = Normalizador::fecha($d[$campo] ?? null);
                if ($n[$campo] === null && ($obligatoria || ($d[$campo] ?? null) !== null)) {
                    self::nota($err, $campo, 'formato', 'Fecha inválida o vacía.');
                }
            }
            if ($n['fecha_desembolso'] !== null && $n['fecha_desembolso'] > $corte->toDateString()) {
                self::nota($err, 'fecha_desembolso', 'posterior_al_corte', 'La fecha de desembolso es posterior a la fecha de corte.');
            }
            $n['plazo'] = Normalizador::entero($d['pagos'] ?? null);
            if ($n['plazo'] === null || $n['plazo'] <= 0) {
                self::nota($err, 'pagos', 'formato', 'Número de pagos inválido.');
            }
            $n['monto'] = Normalizador::monto($d['capital'] ?? null);
            if ($n['monto'] === null || ! BigDecimal::of($n['monto'])->isPositive()) {
                self::nota($err, 'capital', 'formato', 'Monto del crédito (Capital) inválido.');
            }
            foreach (['cuota', 'cuota_cargos_calendario', 'total_pagado', 'total_condonado'] as $campo) {
                $n[$campo] = ($d[$campo] ?? null) === null ? null : Normalizador::monto($d[$campo]);
                if (($d[$campo] ?? null) !== null && $n[$campo] === null) {
                    self::nota($err, $campo, 'formato', 'Monto inválido.');
                }
            }
            $n['ciclo'] = max(1, Normalizador::entero($d['ciclo'] ?? null) ?? 1);
            $tipoCliente = Normalizador::codigo($d['tipo_cliente'] ?? null);
            $n['tipo_cliente'] = $tipoCliente !== null && str_starts_with($tipoCliente, 'RENOV') ? 'renovacion' : ($n['ciclo'] > 1 ? 'renovacion' : 'nuevo');
            $sub = Normalizador::codigo($d['substatus'] ?? null);
            $n['subestatus'] = $sub !== null ? mb_substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($sub)), '_'), 0, 40) ?: null : null;
            $n['dias_vencido_origen'] = Normalizador::entero($d['dias_vencido'] ?? null) ?? Normalizador::entero($d['dias_atraso'] ?? null);

            // Saldos por concepto (Σ = Saldo actual).
            $saldos = [];
            $suma = Decimal::monto(0);
            foreach (array_keys(Plantillas::CONCEPTOS) as $categoria) {
                $v = Normalizador::montoOCero($d['saldo_'.$categoria] ?? null);
                if ($v === null || BigDecimal::of($v)->isNegative()) {
                    self::nota($err, 'saldo_'.$categoria, 'formato', 'Saldo inválido o negativo.');

                    continue;
                }
                if (BigDecimal::of($v)->isPositive()) {
                    $saldos[$categoria] = $v;
                    $suma = $suma->plus($v);
                }
            }
            $n['saldos'] = $saldos;
            $n['saldo_actual'] = Normalizador::monto($d['saldo_actual'] ?? null);
            if ($n['saldo_actual'] === null) {
                self::nota($err, 'saldo_actual', 'formato', 'Saldo actual inválido.');
            } elseif (! $suma->isEqualTo($n['saldo_actual'])) {
                self::nota($err, 'saldo_actual', 'suma_conceptos', "La suma de los saldos por concepto ({$suma}) no es igual al Saldo actual ({$n['saldo_actual']}).");
            }
            if (! isset($saldos['capital'])) {
                self::nota($err, 'saldo_capital', 'sin_capital', 'El contrato no tiene saldo de capital (no se migran contratos liquidados).');
            }

            // Calendario remanente.
            $this->validarCalendario($lote, $fila, $n, $saldos, $corte, $err, $adv);

            // Persona (dedupe).
            $clave = $this->personas->clave($d['curp'] ?? null, $d['rfc'] ?? null);
            if ($clave === null) {
                self::nota($adv, 'curp', 'sin_curp_rfc', 'Sin CURP ni RFC: el dedupe solo usa el número de cliente.');
            } else {
                $nombre = Normalizador::codigo(trim(($d['nombres'] ?? '').' '.($d['apellido_paterno'] ?? '').' '.($d['apellido_materno'] ?? ''))) ?? '';
                if (isset($identidades[$clave]) && $identidades[$clave]['nombre'] !== $nombre) {
                    self::nota($adv, 'curp', 'nombre_distinto', "La misma CURP/RFC aparece en la fila {$identidades[$clave]['fila']} con otro nombre; se usa una sola persona.");
                }
                $identidades[$clave] ??= ['nombre' => $nombre, 'fila' => $fila->numero_fila];
            }
            if ($this->personas->buscar($d['curp'] ?? null, $d['rfc'] ?? null, $n['cliente']) !== null) {
                self::nota($adv, 'cliente', 'persona_existente', 'La persona ya existe en CoreLana: se reutiliza.');
            }

            $this->guardar($fila, $n, $err, $adv, $clave);
        }
    }

    /**
     * @param  array<string, mixed>  $n
     * @param  array<string, string>  $saldos
     * @param  list<array{campo: string, codigo: string, mensaje: string}>  $err
     * @param  list<array{campo: string, codigo: string, mensaje: string}>  $adv
     */
    private function validarCalendario(LoteMigracion $lote, FilaMigracion $fila, array &$n, array $saldos, CarbonImmutable $corte, array &$err, array &$adv): void
    {
        $cuotas = FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'cuota')->where('clave', $fila->clave)->get()
            ->sortBy(fn (FilaMigracion $c) => Normalizador::entero($c->datos['numero_cuota'] ?? null) ?? PHP_INT_MAX)->values();
        if ($cuotas->isEmpty()) {
            self::nota($err, 'calendario', 'sin_calendario', 'El contrato no tiene cuotas pendientes en el archivo de calendario.');
            $n['dias_vencido_calculado'] = null;

            return;
        }
        $sumas = [];
        $anteriorVenc = null;
        $anteriorNumero = null;
        $malas = 0;
        $vencidaMasAntigua = null;
        foreach ($cuotas as $c) {
            $cd = $c->datos;
            $ce = [];
            $cn = ['contrato' => $fila->clave];
            $cn['numero'] = Normalizador::entero($cd['numero_cuota'] ?? null);
            $cn['fecha_vencimiento'] = Normalizador::fecha($cd['fecha_vencimiento'] ?? null);
            $cn['fecha_inicio'] = Normalizador::fecha($cd['fecha_inicio'] ?? null)
                ?? $anteriorVenc ?? ($cn['numero'] === 1 ? ($n['fecha_desembolso'] ?? null) : null);
            if ($cn['numero'] === null || $cn['numero'] < 1) {
                self::nota($ce, 'numero_cuota', 'formato', 'Número de cuota inválido.');
            } elseif ($anteriorNumero !== null && $cn['numero'] === $anteriorNumero) {
                self::nota($ce, 'numero_cuota', 'cuota_duplicada', 'Número de cuota repetido en el contrato.');
            }
            if ($cn['fecha_vencimiento'] === null) {
                self::nota($ce, 'fecha_vencimiento', 'formato', 'Fecha de vencimiento inválida.');
            }
            if ($cn['fecha_inicio'] === null) {
                self::nota($ce, 'fecha_inicio', 'requerido', 'Falta la fecha de inicio de la primera cuota pendiente.');
            } elseif ($cn['fecha_vencimiento'] !== null && $cn['fecha_inicio'] >= $cn['fecha_vencimiento']) {
                self::nota($ce, 'fecha_inicio', 'fechas_invalidas', 'El inicio de la cuota debe ser anterior a su vencimiento.');
            }
            if ($anteriorVenc !== null && $cn['fecha_vencimiento'] !== null && $cn['fecha_vencimiento'] <= $anteriorVenc) {
                self::nota($ce, 'fecha_vencimiento', 'fechas_desordenadas', 'Los vencimientos deben ser crecientes.');
            }
            $conceptos = [];
            foreach (array_keys(Plantillas::CONCEPTOS) as $categoria) {
                $v = Normalizador::montoOCero($cd['c_'.$categoria] ?? null);
                if ($v === null || BigDecimal::of($v)->isNegative()) {
                    self::nota($ce, $categoria, 'formato', 'Monto inválido o negativo.');

                    continue;
                }
                if (BigDecimal::of($v)->isPositive()) {
                    $conceptos[$categoria] = $v;
                    $sumas[$categoria] = ($sumas[$categoria] ?? Decimal::monto(0))->plus($v);
                }
            }
            if ($conceptos === []) {
                self::nota($ce, 'conceptos', 'cuota_sin_saldo', 'La cuota no tiene saldo pendiente (no se migran cuotas pagadas).');
            }
            $cn['conceptos'] = $conceptos;
            if ($cn['fecha_vencimiento'] !== null && $cn['fecha_vencimiento'] < $corte->toDateString()) {
                $vencidaMasAntigua ??= $cn['fecha_vencimiento'];
            }
            $this->guardar($c, $cn, $ce, []);
            if ($ce !== []) {
                $malas++;
            }
            $anteriorVenc = $cn['fecha_vencimiento'] ?? $anteriorVenc;
            $anteriorNumero = $cn['numero'];
        }
        if ($malas > 0) {
            self::nota($err, 'calendario', 'calendario_invalido', "{$malas} cuota(s) del calendario tienen errores.");
        }
        foreach (array_unique([...array_keys($saldos), ...array_keys($sumas)]) as $categoria) {
            $s = Decimal::monto($saldos[$categoria] ?? '0');
            $c = $sumas[$categoria] ?? Decimal::monto(0);
            if (! $s->isEqualTo($c)) {
                self::nota($err, 'calendario', 'calendario_no_cuadra', "El calendario suma {$c} en {$categoria} y el saldo del contrato es {$s}.");
            }
        }
        $dias = $vencidaMasAntigua !== null ? (int) CarbonImmutable::parse($vencidaMasAntigua)->diffInDays($corte) : 0;
        $n['dias_vencido_calculado'] = $dias;
        if ($n['dias_vencido_origen'] !== null && $n['dias_vencido_origen'] !== $dias) {
            self::nota($adv, 'dias_vencido', 'dias_distintos', "Lendus reporta {$n['dias_vencido_origen']} días vencido y el calendario da {$dias}.");
        }
        if (($n['estatus'] ?? null) === 'vencido' && $dias === 0) {
            self::nota($adv, 'estatus', 'vencido_sin_atraso', 'Contrato VENCIDO sin cuotas vencidas en el calendario.');
        }
        $ultima = $cuotas->last()?->normalizado['fecha_vencimiento'] ?? null;
        if (($n['fecha_vencimiento'] ?? null) !== null && $ultima !== null && $ultima !== $n['fecha_vencimiento']) {
            self::nota($adv, 'fecha_vencimiento', 'vencimiento_distinto', "La última cuota vence el {$ultima} y el contrato reporta {$n['fecha_vencimiento']}.");
        }
        $n['cuotas'] = $cuotas->count();
    }

    public function aplicarFila(LoteMigracion $lote, FilaMigracion $fila, User $usuario, ResolutorMapeos $mapeos): void
    {
        $n = $fila->normalizado;
        $d = $fila->datos;
        $corte = $lote->fecha_corte ?? throw new ErrorMigracion('sin_fecha_corte', 'El lote de cartera requiere fecha de corte.');

        [$personaId, $creada] = $this->personas->obtenerOCrear($d, $n['cliente'] ?? null, $usuario->id);
        $cliente = $this->cliente($personaId, (int) $n['sucursal_id'], (int) $n['gestor_usuario_id'], $usuario->id);

        $cuotas = [];
        $filasCuota = FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'cuota')->where('clave', $fila->clave)
            ->whereIn('estado', [EstadoFila::Valida->value, EstadoFila::Aplicada->value])->get()
            ->sortBy(fn (FilaMigracion $c) => (int) ($c->normalizado['numero'] ?? 0))->values();
        foreach ($filasCuota as $c) {
            $cuotas[] = new DatosCuotaMigrada(
                (int) $c->normalizado['numero'],
                CarbonImmutable::parse((string) $c->normalizado['fecha_inicio'])->startOfDay(),
                CarbonImmutable::parse((string) $c->normalizado['fecha_vencimiento'])->startOfDay(),
                array_map('strval', (array) $c->normalizado['conceptos']),
            );
        }
        $neto = DB::table('colocaciones_migracion')->where('empresa_id', $lote->empresa_id)->where('numero_contrato', $fila->clave)
            ->orderByDesc('id')->value('desembolsado_neto');
        $monto = (string) $n['monto'];
        $desembolsoNeto = $neto !== null && BigDecimal::of((string) $neto)->isPositive() && ! BigDecimal::of((string) $neto)->isGreaterThan($monto) ? (string) $neto : $monto;

        $credito = $this->creditos->crearMigrado(new DatosCreditoMigrado(
            origenUuid: $fila->uuid,
            numeroContrato: (string) $fila->clave,
            numeroContratoOrigen: (string) $fila->clave,
            clienteId: $cliente->id,
            personaId: $personaId,
            versionProductoId: (int) $n['version_producto_id'],
            sucursalId: (int) $n['sucursal_id'],
            promotorUsuarioId: (int) $n['promotor_usuario_id'],
            gestorUsuarioId: (int) $n['gestor_usuario_id'],
            estado: $n['estatus'] === 'vencido' ? EstadoCredito::Vencido : EstadoCredito::Vigente,
            fechaCorte: $corte,
            fechaDesembolso: CarbonImmutable::parse((string) $n['fecha_desembolso'])->startOfDay(),
            monto: $monto,
            desembolsoNeto: $desembolsoNeto,
            tasaAnual: (string) $n['tasa_anual'],
            tasaMoratoriaAnual: (string) ($n['tasa_moratoria'] ?? '0'),
            frecuencia: Frecuencia::from((string) $n['frecuencia']),
            plazo: (int) $n['plazo'],
            cuotas: $cuotas,
            fechaPrimerPago: isset($n['fecha_primer_pago']) ? CarbonImmutable::parse((string) $n['fecha_primer_pago'])->startOfDay() : null,
            ciclo: (int) ($n['ciclo'] ?? 1),
            tipoCliente: (string) ($n['tipo_cliente'] ?? 'nuevo'),
            cuota: isset($n['cuota']) ? (string) $n['cuota'] : null,
            cuotaCargosCalendario: isset($n['cuota_cargos_calendario']) ? (string) $n['cuota_cargos_calendario'] : null,
            subestatus: isset($n['subestatus']) ? (string) $n['subestatus'] : null,
            comentario: $d['comentario'] ?? null,
            usuarioId: $usuario->id,
            metadatos: ['lote_uuid' => $lote->uuid, 'fila' => $fila->numero_fila, 'dias_vencido_origen' => $n['dias_vencido_origen'] ?? null],
        ));

        foreach ($filasCuota as $c) {
            $this->marcarAplicada($c, 'credito', $credito->id, $credito->uuid);
        }
        $fila->normalizado = $n + ['persona_creada' => $creada];
        $this->marcarAplicada($fila, 'credito', $credito->id, $credito->uuid);
        foreach (['colocaciones_migracion', 'pagos_historicos_migracion'] as $tabla) {
            DB::table($tabla)->where('empresa_id', $lote->empresa_id)->where('numero_contrato', $fila->clave)->whereNull('credito_id')->update(['credito_id' => $credito->id]);
        }
    }

    private function cliente(int $personaId, int $sucursalId, int $gestorId, int $usuarioId): Cliente
    {
        /** @var Cliente|null $cliente */
        $cliente = Cliente::query()->where('persona_id', $personaId)->first();
        if ($cliente === null) {
            return $this->roles->altaCliente(Persona::query()->findOrFail($personaId), [
                'sucursal_id' => $sucursalId, 'gestor_usuario_id' => $gestorId, 'estado' => EstadoCliente::Activo->value,
            ], $usuarioId);
        }
        if ($cliente->estado !== EstadoCliente::Activo && $cliente->estado->puedeTransitarA(EstadoCliente::Activo)) {
            $cliente = $this->roles->cambiarEstadoCliente($cliente, EstadoCliente::Activo, 'Crédito migrado del sistema anterior');
        }

        return $cliente;
    }

    public function finalizar(LoteMigracion $lote, User $usuario): array
    {
        $ids = $this->entidades($lote, 'credito');
        $importes = [];
        foreach (Credito::query()->whereIn('id', $ids)->orderBy('id')->get() as $credito) {
            foreach ($this->creditos->importesApertura($credito) as $concepto => $monto) {
                $importes[$concepto] = ($importes[$concepto] ?? Decimal::monto(0))->plus($monto);
            }
            $this->avanzarFolioContrato($credito);
        }
        $importes = array_filter($importes, fn (BigDecimal $v) => $v->isPositive());
        $poliza = ['estado' => 'sin_importe', 'uuid' => null, 'importes' => array_map('strval', $importes)];
        if ($importes !== []) {
            $evento = new EventoContable(
                empresaId: $lote->empresa_id,
                tipo: InstalarReglaContableMigracion::EVENTO,
                uuidOrigen: $lote->uuid,
                fechaContable: $lote->fecha_corte ?? CarbonImmutable::today(),
                importes: array_map('strval', $importes),
                terceros: ['principal' => new TerceroContable('lote_migracion', $lote->id, $lote->uuid)],
                concepto: mb_substr("Saldos iniciales de migración — lote {$lote->nombre_archivo}", 0, 250),
                usuarioId: $usuario->id,
            );
            if ($this->regla->asegurar()) {
                $p = $this->motor->contabilizar($evento);
                $poliza['estado'] = 'contabilizada';
                $poliza['uuid'] = $p->uuid;
                $lote->forceFill(['poliza_uuid' => $p->uuid]);
            } else {
                $poliza['estado'] = 'pendiente';
                $this->outbox->registrar('migracion.contabilizacion_pendiente', 'lote_migracion', $lote->id, [
                    'evento_contable' => $evento->contenidoCanonico(), 'motivo' => 'sin_catalogo',
                ]);
            }
        }

        return [
            'creditos' => count($ids),
            'personas_nuevas' => FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'credito')->where('estado', EstadoFila::Aplicada->value)->whereRaw("(normalizado->>'persona_creada')::boolean")->count(),
            'poliza' => $poliza,
        ];
    }

    /**
     * Un contrato de Lendus con el formato de CoreLana (<PRE><AA><L><n>) adelanta el consecutivo de
     * Folios de su sucursal/año/letra (mismo ámbito que Originacion\Servicios\NumeroContrato) para que
     * Originación nunca genere un número ya ocupado.
     */
    private function avanzarFolioContrato(Credito $credito): void
    {
        if (preg_match('/^([A-Z]{3})([0-9]{2})([A-Z])([0-9]{4,})$/', $credito->numero_contrato, $m) !== 1) {
            return;
        }
        $sucursalId = DB::table('sucursales')->where('empresa_id', $credito->empresa_id)->where('prefijo_contrato', $m[1])->value('id');
        if ($sucursalId === null) {
            return;
        }
        $ahora = Carbon::now();
        DB::statement(
            'INSERT INTO secuencias_folios (empresa_id, serie, ambito, prefijo, relleno, ultimo_valor, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (empresa_id, serie, ambito) DO UPDATE SET ultimo_valor = GREATEST(secuencias_folios.ultimo_valor, EXCLUDED.ultimo_valor), updated_at = EXCLUDED.updated_at',
            [$credito->empresa_id, 'contrato', "{$sucursalId}:{$m[2]}:{$m[3]}", '', 4, (int) $m[4], $ahora, $ahora]
        );
    }

    public function bloqueosReversion(LoteMigracion $lote): array
    {
        $motivos = [];
        foreach (Credito::query()->whereIn('id', $this->entidades($lote, 'credito'))->orderBy('id')->get() as $credito) {
            if ($credito->estado === EstadoCredito::Cancelado) {
                continue;
            }
            $propios = $this->creditos->operacionesPosteriores($credito);
            if (DB::table('pagos')->where('credito_id', $credito->id)->exists()) {
                $propios[] = 'pagos registrados';
            }
            foreach ($propios as $m) {
                $motivos[] = "{$credito->numero_contrato}: {$m}";
            }
        }

        return $motivos;
    }

    public function revertir(LoteMigracion $lote, User $usuario, string $motivo): void
    {
        foreach (Credito::query()->whereIn('id', $this->entidades($lote, 'credito'))->orderBy('id')->get() as $credito) {
            $this->creditos->revertirMigrado($credito->uuid, $motivo, $usuario);
            foreach (['colocaciones_migracion', 'pagos_historicos_migracion'] as $tabla) {
                DB::table($tabla)->where('empresa_id', $lote->empresa_id)->where('credito_id', $credito->id)->update(['credito_id' => null]);
            }
        }
        if ($lote->poliza_uuid !== null) {
            $this->motor->reversarPorOrigen(InstalarReglaContableMigracion::EVENTO, $lote->uuid, 'Reversión del lote de migración: '.$motivo, $usuario->id, $lote->fecha_corte, $usuario->id);
        }
    }
}
