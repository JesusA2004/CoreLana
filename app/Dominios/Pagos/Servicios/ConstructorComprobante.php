<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Creditos\Datos\ResultadoAplicacion;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Datos\DatosComprobantePago;
use App\Dominios\Pagos\Datos\SolicitudPago;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\MedioPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Dominios\Tesoreria\Servicios\ResolutorCuentaDeposito;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Arma los datos del recibo oficial (fotografía inmutable en recibos.datos), del comprobante de
 * ticket (DatosComprobantePago) y de la simulación en línea. Sin cálculos financieros propios: todo
 * sale de la aplicación de Créditos y de saldos_credito.
 */
final class ConstructorComprobante
{
    /** Orden y etiqueta del desglose por concepto. */
    private const ETIQUETAS = [
        'capital' => 'Capital',
        'interes_ordinario' => 'Interés ordinario',
        'interes_moratorio' => 'Interés moratorio',
        'cargo_inicial' => 'Cargos de inicio',
        'cargo_calendario' => 'Comisiones y cargos',
        'cargo_vencimiento' => 'Penalización por atraso',
        'cargo_evento' => 'Cargos por evento',
        'seguro' => 'Seguros',
        'iva' => 'IVA',
        'saldo_a_favor' => 'Saldo a favor (excedente)',
    ];

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public static function etiqueta(string $categoria): string
    {
        $clave = str_starts_with($categoria, 'iva_') ? 'iva' : $categoria;

        return self::ETIQUETAS[$clave] ?? ucfirst(str_replace('_', ' ', $categoria));
    }

    /**
     * Desglose agrupado por etiqueta en el orden de ETIQUETAS.
     *
     * @param  iterable<array{0: string, 1: BigDecimal|string}>  $partidas  [categoria, monto]
     * @return list<array{concepto: string, monto: string}>
     */
    public static function desglose(iterable $partidas): array
    {
        $sumas = [];
        foreach ($partidas as [$categoria, $monto]) {
            $clave = str_starts_with($categoria, 'iva_') ? 'iva' : $categoria;
            $sumas[$clave] = ($sumas[$clave] ?? Decimal::monto(0))->plus(Decimal::monto($monto));
        }
        $orden = array_keys(self::ETIQUETAS);
        uksort($sumas, fn ($a, $b) => (array_search($a, $orden, true) === false ? 99 : array_search($a, $orden, true)) <=> (array_search($b, $orden, true) === false ? 99 : array_search($b, $orden, true)));
        $resultado = [];
        foreach ($sumas as $clave => $monto) {
            if (! $monto->isZero()) {
                $resultado[] = ['concepto' => self::etiqueta($clave), 'monto' => (string) $monto];
            }
        }

        return $resultado;
    }

    /**
     * Detalles de dinero de un movimiento de pago de Créditos (efecto pago / saldo_a_favor, importe positivo).
     *
     * @return list<array{efecto: string, categoria: string, tipo_concepto: string|null, codigo: string|null, monto: string, es_pago_adelantado: bool, dias_vencido_cuota: int|null, cuota_id: int|null, cuota_uuid: string|null, numero_cuota: int|null, fecha_cuota: string|null}>
     */
    public static function detallesDePago(string $movimientoUuid): array
    {
        $filas = DB::table('detalles_movimiento_credito as d')
            ->join('movimientos_credito as m', 'm.id', '=', 'd.movimiento_id')
            ->leftJoin('cuotas as cu', 'cu.id', '=', 'd.cuota_id')
            ->leftJoin('conceptos_cuota as cc', 'cc.id', '=', 'd.concepto_cuota_id')
            ->where('m.uuid', $movimientoUuid)->whereIn('d.efecto', ['pago', 'saldo_a_favor'])->where('d.monto', '>', 0)
            ->orderBy('d.id')
            ->get(['d.efecto', 'd.categoria', 'd.tipo_concepto', 'd.monto', 'd.es_pago_adelantado', 'd.dias_vencido_cuota', 'd.cuota_id',
                'cu.uuid as cuota_uuid', 'cu.numero as numero_cuota', 'cu.fecha_vencimiento as fecha_cuota', 'cc.codigo']);
        $r = [];
        foreach ($filas as $f) {
            $r[] = [
                'efecto' => (string) $f->efecto,
                'categoria' => (string) $f->categoria,
                'tipo_concepto' => $f->tipo_concepto !== null ? (string) $f->tipo_concepto : null,
                'codigo' => $f->codigo !== null ? (string) $f->codigo : null,
                'monto' => Decimal::texto((string) $f->monto),
                'es_pago_adelantado' => (bool) $f->es_pago_adelantado,
                'dias_vencido_cuota' => $f->dias_vencido_cuota !== null ? (int) $f->dias_vencido_cuota : null,
                'cuota_id' => $f->cuota_id !== null ? (int) $f->cuota_id : null,
                'cuota_uuid' => $f->cuota_uuid !== null ? (string) $f->cuota_uuid : null,
                'numero_cuota' => $f->numero_cuota !== null ? (int) $f->numero_cuota : null,
                'fecha_cuota' => $f->fecha_cuota !== null ? substr((string) $f->fecha_cuota, 0, 10) : null,
            ];
        }

        return $r;
    }

    /** Efecto neto de un movimiento de Créditos sobre el saldo (cargo/ajuste +, pago/condonación −). */
    public static function efectoNeto(string $movimientoUuid): BigDecimal
    {
        $neto = DB::table('detalles_movimiento_credito as d')->join('movimientos_credito as m', 'm.id', '=', 'd.movimiento_id')
            ->where('m.uuid', $movimientoUuid)
            ->selectRaw("COALESCE(SUM(CASE d.efecto WHEN 'cargo' THEN d.monto WHEN 'ajuste' THEN d.monto WHEN 'pago' THEN -d.monto WHEN 'condonacion' THEN -d.monto ELSE 0 END), 0)::text AS n")
            ->value('n');

        return Decimal::monto(is_string($neto) ? $neto : '0');
    }

    /** «JUAN P.»: nombre parcial para tickets (sin PII completa). */
    public static function nombreCorto(?string $nombreCompleto): ?string
    {
        if ($nombreCompleto === null || trim($nombreCompleto) === '') {
            return null;
        }
        $partes = preg_split('/\s+/', mb_strtoupper(trim($nombreCompleto))) ?: [];
        $primero = $partes[0] ?? '';

        return isset($partes[1]) ? $primero.' '.mb_substr($partes[1], 0, 1).'.' : $primero;
    }

    /** @return array{nombre: string, razon_social: string, rfc: string|null, telefono: null} */
    public function empresa(): array
    {
        /** @var Empresa $empresa */
        $empresa = Empresa::query()->findOrFail($this->contexto->idRequerido());

        return ['nombre' => $empresa->nombre_comercial, 'razon_social' => $empresa->razon_social, 'rfc' => $empresa->rfc, 'telefono' => null];
    }

    public function zonaHoraria(): string
    {
        return (string) (Empresa::query()->whereKey($this->contexto->idRequerido())->value('zona_horaria') ?: config('app.timezone'));
    }

    /** @return array{fecha: string|null, monto: string|null, numero: int|null} */
    public function proximoPago(Credito $credito): array
    {
        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->first();
        if ($saldo === null || $saldo->numero_siguiente_pago === null || $saldo->saldo_total->isZero()) {
            return ['fecha' => null, 'monto' => null, 'numero' => null];
        }
        $monto = DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
            ->where('cu.credito_id', $credito->id)->where('cu.vigente', true)->where('cu.numero', $saldo->numero_siguiente_pago)
            ->selectRaw('COALESCE(SUM(cc.saldo), 0)::text AS s')->value('s');

        return [
            'fecha' => $saldo->fecha_siguiente_pago?->toDateString(),
            'monto' => Decimal::texto((string) $monto),
            'numero' => $saldo->numero_siguiente_pago,
        ];
    }

    /** @return array{referencia: string|null, banco: string|null, clabe_enmascarada: string|null, beneficiario: string|null, convenio: string|null} */
    public function deposito(Credito $credito): array
    {
        $referencias = app(GeneradorReferenciaPago::class);
        $referencia = $referencias->vigente('credito', $credito->id)?->referencia;
        try {
            $cuenta = app(ResolutorCuentaDeposito::class)->paraCredito($credito->id);
        } catch (ErrorTesoreria) {
            $cuenta = null;
        }

        return [
            'referencia' => $referencia,
            'banco' => $cuenta?->bancoNombre,
            'clabe_enmascarada' => $cuenta?->clabeEnmascarada,
            'beneficiario' => $cuenta?->beneficiario,
            'convenio' => $cuenta?->convenio,
        ];
    }

    public function urlValidacion(string $reciboUuid): string
    {
        $empresaUuid = (string) Empresa::query()->whereKey($this->contexto->idRequerido())->value('uuid');

        return URL::signedRoute('api.v1.pagos.recibos.validar', ['empresa' => $empresaUuid, 'recibo' => $reciboUuid]);
    }

    /**
     * Fotografía inmutable del recibo oficial (recibos.datos).
     *
     * @return array<string, mixed>
     */
    public function datosRecibo(Pago $pago, Credito $credito, string $reciboUuid, string $folioRecibo, CarbonImmutable $emitidoEn): array
    {
        $zona = $this->zonaHoraria();
        $aplicaciones = AplicacionPago::query()->where('pago_id', $pago->id)->whereNull('reverso_pago_id')->orderBy('id')->get();
        $adelantado = Decimal::sumar($aplicaciones->where('es_pago_adelantado', true)->map(fn (AplicacionPago $a) => $a->monto)->all());
        $operador = $pago->operado_por !== null ? User::query()->find($pago->operado_por) : null;
        $medio = MedioPago::query()->find($pago->medio_pago_id);
        $sucursal = DB::table('sucursales')->where('id', $credito->sucursal_id)->value('nombre');
        $persona = DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo');
        $deposito = $this->deposito($credito);
        $proximo = $this->proximoPago($credito);

        return [
            'empresa' => $this->empresa(),
            'sucursal' => is_string($sucursal) ? $sucursal : null,
            'recibo' => ['uuid' => $reciboUuid, 'folio' => $folioRecibo],
            'pago' => [
                'uuid' => $pago->uuid,
                'folio' => $pago->folio,
                'fecha_valor' => $pago->fecha_valor->toDateString(),
                'monto' => (string) $pago->monto,
                'monto_letras' => NumeroALetras::pesos($pago->monto),
                'aplicado' => (string) ($pago->monto_aplicado ?? Decimal::monto(0)),
                'excedente' => (string) ($pago->excedente ?? Decimal::monto(0)),
                'saldo_a_favor' => (string) ($pago->saldo_a_favor ?? Decimal::monto(0)),
                'pago_adelantado' => (string) $adelantado,
                'medio' => $medio?->nombre,
                'referencia_externa' => $pago->referencia_externa,
                'canal' => $pago->canal->value,
                'extemporaneo' => $pago->extemporaneo,
            ],
            'fecha_hora' => $emitidoEn->setTimezone($zona)->format('d/m/Y H:i'),
            'cliente' => [
                'nombre' => is_string($persona) ? $persona : null,
                'nombre_corto' => self::nombreCorto(is_string($persona) ? $persona : null),
            ],
            'credito' => ['uuid' => $credito->uuid, 'numero_contrato' => $credito->numero_contrato],
            'desglose' => self::desglose($aplicaciones->map(fn (AplicacionPago $a) => [$a->categoria, $a->monto])->all()),
            'saldo' => [
                'anterior' => (string) ($pago->saldo_anterior ?? Decimal::monto(0)),
                'actual' => (string) ($pago->saldo_posterior ?? Decimal::monto(0)),
            ],
            'proximo_pago' => ['fecha' => $proximo['fecha'], 'monto' => $proximo['monto']],
            'operador' => [
                'nombre' => $operador?->name,
                'rol' => $pago->canal === CanalPago::Campo ? 'Gestor' : ($pago->canal->usaCaja() ? 'Cajero' : 'Registró'),
            ],
            'referencia_pago' => $deposito['referencia'],
            'cuenta_deposito' => ['banco' => $deposito['banco'], 'clabe_enmascarada' => $deposito['clabe_enmascarada']],
            'url_validacion' => $this->urlValidacion($reciboUuid),
        ];
    }

    /** Comprobante para ticket a partir del recibo (si existe) o del pago (provisional). */
    public function comprobante(Pago $pago, ?int $reimpresion = null): DatosComprobantePago
    {
        /** @var Recibo|null $recibo */
        $recibo = Recibo::query()->where('pago_id', $pago->id)->first();
        if ($recibo !== null) {
            $d = $recibo->datos;

            return new DatosComprobantePago(
                empresa: (array) $d['empresa'],
                sucursal: $d['sucursal'] ?? null,
                gestor: $d['operador']['nombre'] ?? null,
                clienteNombreCorto: $d['cliente']['nombre_corto'] ?? null,
                numeroContrato: $d['credito']['numero_contrato'] ?? null,
                creditoUuid: $d['credito']['uuid'] ?? null,
                pagoUuid: $pago->uuid,
                pagoFolio: $pago->folio,
                monto: (string) $pago->monto,
                excedente: (string) ($d['pago']['saldo_a_favor'] ?? '0.00'),
                estado: $pago->estado->value,
                saldoAntes: (string) $d['saldo']['anterior'],
                saldoDespues: (string) $d['saldo']['actual'],
                provisional: false,
                proximoPagoFecha: $d['proximo_pago']['fecha'] ?? null,
                proximoPagoMonto: $d['proximo_pago']['monto'] ?? null,
                folio: $recibo->folio,
                fechaHora: (string) $d['fecha_hora'],
                reimpresion: $reimpresion,
                referenciaPago: $d['referencia_pago'] ?? null,
                bancoDeposito: $d['cuenta_deposito']['banco'] ?? null,
                clabeEnmascarada: $d['cuenta_deposito']['clabe_enmascarada'] ?? null,
                urlValidacion: $d['url_validacion'] ?? null,
                desglose: array_values((array) ($d['desglose'] ?? [])),
            );
        }

        /** @var Credito|null $credito */
        $credito = $pago->credito_id !== null ? Credito::query()->find($pago->credito_id) : null;
        $antes = $credito !== null ? $this->saldoTotal($credito) : Decimal::monto(0);
        $despues = $antes->minus($pago->monto);
        $operador = $pago->operado_por !== null ? User::query()->find($pago->operado_por) : null;
        $deposito = $credito !== null ? $this->deposito($credito) : ['referencia' => null, 'banco' => null, 'clabe_enmascarada' => null];
        $proximo = $credito !== null ? $this->proximoPago($credito) : ['fecha' => null, 'monto' => null];
        $persona = $credito !== null ? DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo') : null;

        return new DatosComprobantePago(
            empresa: $this->empresa(),
            sucursal: $this->nombreSucursal($pago->sucursal_id),
            gestor: $operador?->name,
            clienteNombreCorto: self::nombreCorto(is_string($persona) ? $persona : null),
            numeroContrato: $credito->numero_contrato ?? $pago->numero_contrato_capturado,
            creditoUuid: $credito?->uuid,
            pagoUuid: $pago->uuid,
            pagoFolio: $pago->folio,
            monto: (string) $pago->monto,
            excedente: '0.00',
            estado: $pago->estado->value,
            saldoAntes: (string) $antes,
            saldoDespues: (string) ($despues->isNegative() ? Decimal::monto(0) : $despues),
            provisional: true,
            proximoPagoFecha: $proximo['fecha'],
            proximoPagoMonto: $proximo['monto'],
            folio: $pago->folio,
            fechaHora: $pago->registrado_en->setTimezone($this->zonaHoraria())->format('d/m/Y H:i'),
            reimpresion: $reimpresion,
            referenciaPago: $deposito['referencia'],
            bancoDeposito: $deposito['banco'],
            clabeEnmascarada: $deposito['clabe_enmascarada'],
            urlValidacion: null,
            desglose: [],
        );
    }

    /**
     * Resultado de una simulación (transacción revertida): comprobante con la prelación exacta.
     *
     * @return array<string, mixed>
     */
    public function desdeSimulacion(Credito $credito, SolicitudPago $s, ResultadoAplicacion $r): array
    {
        $detalles = self::detallesDePago($r->movimientoUuid);
        $despues = $this->saldoTotal($credito);
        $antes = $despues->minus(self::efectoNeto($r->movimientoUuid));
        $persona = DB::table('personas')->where('id', $credito->persona_id)->value('nombre_completo');
        $proximo = $this->proximoPago($credito);
        $deposito = $this->deposito($credito);
        $datos = new DatosComprobantePago(
            empresa: $this->empresa(),
            sucursal: $this->nombreSucursal($credito->sucursal_id),
            gestor: $s->operador?->name,
            clienteNombreCorto: self::nombreCorto(is_string($persona) ? $persona : null),
            numeroContrato: $credito->numero_contrato,
            creditoUuid: $credito->uuid,
            pagoUuid: null,
            pagoFolio: null,
            monto: (string) $s->monto,
            excedente: $r->saldoAFavor,
            estado: $r->estado(),
            saldoAntes: (string) $antes,
            saldoDespues: (string) $despues,
            provisional: false,
            proximoPagoFecha: $proximo['fecha'],
            proximoPagoMonto: $proximo['monto'],
            folio: null,
            fechaHora: CarbonImmutable::now()->setTimezone($this->zonaHoraria())->format('d/m/Y H:i'),
            reimpresion: null,
            referenciaPago: $deposito['referencia'],
            bancoDeposito: $deposito['banco'],
            clabeEnmascarada: $deposito['clabe_enmascarada'],
            urlValidacion: null,
            desglose: self::desglose(array_map(fn ($a) => [$a['efecto'] === 'saldo_a_favor' ? 'saldo_a_favor' : $a['categoria'], $a['monto']], $detalles)),
            simulacion: true,
        );

        return $datos->aArreglo() + [
            'aplicaciones' => array_map(fn ($a) => [
                'numero_cuota' => $a['numero_cuota'], 'fecha_cuota' => $a['fecha_cuota'], 'categoria' => $a['efecto'] === 'saldo_a_favor' ? 'saldo_a_favor' : $a['categoria'],
                'codigo' => $a['codigo'], 'monto' => $a['monto'], 'es_pago_adelantado' => $a['es_pago_adelantado'],
            ], $detalles),
            'observaciones' => array_map(fn (string $c) => ObservacionesPago::de($c), $r->observaciones),
            'fecha_valor' => $s->fechaValor->toDateString(),
        ];
    }

    public function saldoTotal(Credito $credito): BigDecimal
    {
        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->first();

        return $saldo !== null ? $saldo->saldo_total : Decimal::monto(0);
    }

    private function nombreSucursal(?int $sucursalId): ?string
    {
        $nombre = $sucursalId !== null ? DB::table('sucursales')->where('id', $sucursalId)->value('nombre') : null;

        return is_string($nombre) ? $nombre : null;
    }
}
