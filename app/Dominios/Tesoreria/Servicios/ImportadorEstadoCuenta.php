<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\EstadoCuentaBancario;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Importación idempotente de estados de cuenta.
 *
 *  1. Mismo archivo (SHA-256) ya importado en la cuenta ⇒ se devuelve esa importación, sin duplicar.
 *  2. Pasada de validación (streaming): interpreta cada fila, acumula errores por línea, totales,
 *     periodo y verifica saldos (saldo inicial + abonos − cargos = saldo final). Con cualquier error
 *     el archivo se RECHAZA completo (nada se importa) y se guarda el reporte.
 *  3. Pasada de inserción por lotes (500) con ON CONFLICT (cuenta, hash de línea) DO NOTHING:
 *     una línea ya existente (p. ej. de un estado de cuenta traslapado) se omite.
 *     Hash de línea = SHA-256(contenido canónico + ocurrencia del mismo contenido en el archivo),
 *     así dos movimientos idénticos legítimos del mismo día no se fusionan.
 */
final class ImportadorEstadoCuenta
{
    private const TAMANO_LOTE = 500;

    private const MAX_ERRORES_REPORTE = 200;

    public function __construct(
        private readonly LectorEstadoCuenta $lector,
        private readonly InterpreteLineaEstadoCuenta $interprete,
        private readonly ServicioPosicionEfectivo $posicion,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @return array{estado_cuenta: EstadoCuentaBancario, repetido: bool}
     */
    public function importar(
        CuentaBancaria $cuenta,
        LayoutEstadoCuenta $layout,
        string $ruta,
        string $nombreOriginal,
        BigDecimal|string|null $saldoInicial = null,
        BigDecimal|string|null $saldoFinal = null,
        ?int $usuarioId = null,
    ): array {
        if (! $layout->activo) {
            throw new ErrorTesoreria('El layout está inactivo.', 'tesoreria.layout_inactivo');
        }
        if (! $cuenta->estaActiva()) {
            throw new ErrorTesoreria('La cuenta bancaria está inactiva.', 'tesoreria.cuenta_inactiva');
        }
        $this->validarMapeo($layout);

        $hashArchivo = hash_file('sha256', $ruta) ?: throw new ErrorTesoreria('No se pudo leer el archivo.', 'tesoreria.archivo_ilegible');

        return DB::transaction(function () use ($cuenta, $layout, $ruta, $nombreOriginal, $saldoInicial, $saldoFinal, $usuarioId, $hashArchivo) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["tesoreria|estado_cuenta|{$cuenta->id}|{$hashArchivo}"]);

            $existente = EstadoCuentaBancario::query()
                ->where('cuenta_bancaria_id', $cuenta->id)
                ->where('archivo_hash', $hashArchivo)
                ->where('estado', 'importado')
                ->first();
            if ($existente !== null) {
                return ['estado_cuenta' => $existente, 'repetido' => true];
            }

            $validacion = $this->validar($ruta, $layout, $saldoInicial !== null ? Decimal::desdeEntrada($saldoInicial) : null, $saldoFinal !== null ? Decimal::desdeEntrada($saldoFinal) : null);

            if ($validacion['periodo_desde'] !== null && $validacion['saldo_inicial'] !== null) {
                $saldoSistema = $this->posicion->saldoCuenta($cuenta, $validacion['periodo_desde']->subDay());
                if (! $saldoSistema->isEqualTo($validacion['saldo_inicial'])) {
                    $validacion['advertencias'][] = "El saldo inicial declarado ({$validacion['saldo_inicial']}) difiere del saldo en sistema al día anterior ({$saldoSistema}): puede faltar un estado de cuenta previo.";
                }
            }

            $rechazado = $validacion['errores'] !== [];
            $estado = EstadoCuentaBancario::query()->create([
                'cuenta_bancaria_id' => $cuenta->id,
                'layout_id' => $layout->id,
                'archivo_nombre' => mb_substr($nombreOriginal, 0, 255),
                'archivo_hash' => $hashArchivo,
                'periodo_desde' => $validacion['periodo_desde'],
                'periodo_hasta' => $validacion['periodo_hasta'],
                'saldo_inicial' => $validacion['saldo_inicial'],
                'saldo_final' => $validacion['saldo_final'],
                'total_cargos' => $validacion['total_cargos'],
                'total_abonos' => $validacion['total_abonos'],
                'estado' => $rechazado ? 'rechazado' : 'importado',
                'lineas_leidas' => $validacion['lineas'],
                'lineas_invalidas' => $validacion['invalidas'],
                'reporte' => [
                    'errores' => array_slice($validacion['errores'], 0, self::MAX_ERRORES_REPORTE),
                    'total_errores' => count($validacion['errores']),
                    'advertencias' => $validacion['advertencias'],
                    'saldos' => $validacion['verificacion_saldos'],
                ],
                'importado_por' => $usuarioId,
            ]);

            if (! $rechazado) {
                [$importadas, $duplicadas] = $this->insertar($ruta, $layout, $cuenta, $estado, $usuarioId);
                $estado->archivo_ruta = $this->guardarArchivo($ruta, $layout, $estado);
                $estado->lineas_importadas = $importadas;
                $estado->lineas_duplicadas = $duplicadas;
                $estado->save();

                $this->outbox->registrar('tesoreria.estado_cuenta_importado', 'estado_cuenta_bancario', $estado->id, [
                    'estado_cuenta_uuid' => $estado->uuid,
                    'cuenta_bancaria_uuid' => $cuenta->uuid,
                    'lineas_importadas' => $importadas,
                    'lineas_duplicadas' => $duplicadas,
                    'periodo_desde' => $estado->periodo_desde?->toDateString(),
                    'periodo_hasta' => $estado->periodo_hasta?->toDateString(),
                ]);
            }

            $this->auditoria->registrar('tesoreria.estado_cuenta.'.($rechazado ? 'rechazado' : 'importado'), $estado, null, [
                'cuenta_bancaria_uuid' => $cuenta->uuid,
                'archivo_hash' => $hashArchivo,
                'lineas_leidas' => $estado->lineas_leidas,
                'lineas_importadas' => $estado->lineas_importadas,
                'lineas_duplicadas' => $estado->lineas_duplicadas,
                'errores' => count($validacion['errores']),
            ]);

            return ['estado_cuenta' => $estado, 'repetido' => false];
        });
    }

    /**
     * @return array{lineas: int, invalidas: int, errores: list<array{linea: int, error: string}>, advertencias: list<string>, total_cargos: BigDecimal, total_abonos: BigDecimal, periodo_desde: CarbonImmutable|null, periodo_hasta: CarbonImmutable|null, saldo_inicial: BigDecimal|null, saldo_final: BigDecimal|null, verificacion_saldos: array<string, mixed>}
     */
    private function validar(string $ruta, LayoutEstadoCuenta $layout, ?BigDecimal $saldoInicial, ?BigDecimal $saldoFinal): array
    {
        $lineas = 0;
        $errores = [];
        $cargos = BigDecimal::zero();
        $abonos = BigDecimal::zero();
        $desde = null;
        $hasta = null;
        $primera = null;
        $ultima = null;

        foreach ($this->lector->filas($ruta, $layout) as $numero => $celdas) {
            $lineas++;
            try {
                $linea = $this->interprete->interpretar($numero, $celdas, $layout);
            } catch (InvalidArgumentException $e) {
                $errores[] = ['linea' => $numero, 'error' => $e->getMessage()];

                continue;
            }
            $cargos = $cargos->plus($linea->cargo);
            $abonos = $abonos->plus($linea->abono);
            $desde = $desde === null || $linea->fechaValor->lessThan($desde) ? $linea->fechaValor : $desde;
            $hasta = $hasta === null || $linea->fechaValor->greaterThan($hasta) ? $linea->fechaValor : $hasta;
            $primera ??= $linea;
            $ultima = $linea;
        }

        if ($lineas === 0) {
            $errores[] = ['linea' => 0, 'error' => 'El archivo no contiene movimientos.'];
        }

        // Saldos deducidos de la columna saldo cuando no se capturan (detecta orden descendente).
        $deducidoInicial = null;
        $deducidoFinal = null;
        if ($ultima !== null && $primera->saldo !== null && $ultima->saldo !== null) {
            $descendente = $primera->fechaOperacion->greaterThan($ultima->fechaOperacion);
            $masAntigua = $descendente ? $ultima : $primera;
            $masReciente = $descendente ? $primera : $ultima;
            $deducidoInicial = $masAntigua->saldo?->minus($masAntigua->abono)->plus($masAntigua->cargo);
            $deducidoFinal = $masReciente->saldo;
        }
        $inicial = $saldoInicial ?? $deducidoInicial;
        $final = $saldoFinal ?? $deducidoFinal;

        $verificacion = ['verificado' => false];
        if ($inicial !== null && $final !== null && $errores === []) {
            $calculado = $inicial->plus($abonos)->minus($cargos);
            $verificacion = [
                'verificado' => true,
                'saldo_inicial' => (string) $inicial->toScale(2),
                'total_abonos' => (string) $abonos->toScale(2),
                'total_cargos' => (string) $cargos->toScale(2),
                'saldo_final_calculado' => (string) $calculado->toScale(2),
                'saldo_final_declarado' => (string) $final->toScale(2),
                'cuadra' => $calculado->isEqualTo($final),
            ];
            if (! $calculado->isEqualTo($final)) {
                $errores[] = ['linea' => 0, 'error' => "Los saldos no cuadran: inicial {$inicial} + abonos {$abonos} − cargos {$cargos} = {$calculado}, pero el saldo final es {$final}."];
            }
        }

        $advertencias = [];
        if ($inicial === null || $final === null) {
            $advertencias[] = 'No se verificaron saldos: el layout no trae columna de saldo y no se capturaron saldo inicial y final.';
        }

        return [
            'lineas' => $lineas,
            'invalidas' => count(array_filter($errores, fn ($e) => $e['linea'] > 0)),
            'errores' => $errores,
            'advertencias' => $advertencias,
            'total_cargos' => $cargos->toScale(2),
            'total_abonos' => $abonos->toScale(2),
            'periodo_desde' => $desde,
            'periodo_hasta' => $hasta,
            'saldo_inicial' => $inicial?->toScale(2),
            'saldo_final' => $final?->toScale(2),
            'verificacion_saldos' => $verificacion,
        ];
    }

    /**
     * @return array{0: int, 1: int} [importadas, duplicadas]
     */
    private function insertar(string $ruta, LayoutEstadoCuenta $layout, CuentaBancaria $cuenta, EstadoCuentaBancario $estado, ?int $usuarioId): array
    {
        $ocurrencias = [];
        $lote = [];
        $leidas = 0;
        $importadas = 0;
        $ahora = CarbonImmutable::now();

        foreach ($this->lector->filas($ruta, $layout) as $numero => $celdas) {
            $linea = $this->interprete->interpretar($numero, $celdas, $layout);
            $contenido = $linea->contenido();
            $ocurrencias[$contenido] = ($ocurrencias[$contenido] ?? 0) + 1;
            $leidas++;

            $lote[] = [
                'uuid' => (string) Str::uuid7(),
                'empresa_id' => $cuenta->empresa_id,
                'cuenta_bancaria_id' => $cuenta->id,
                'fecha_operacion' => $linea->fechaOperacion->toDateString(),
                'fecha_valor' => $linea->fechaValor->toDateString(),
                'registrado_en' => $ahora,
                'cargo' => (string) $linea->cargo,
                'abono' => (string) $linea->abono,
                'saldo_reportado' => $linea->saldo !== null ? (string) $linea->saldo : null,
                'referencia' => $linea->referencia,
                'referencia_normalizada' => MovimientoBancario::normalizarReferencia($linea->referencia),
                'concepto' => $linea->concepto,
                'origen' => 'estado_cuenta',
                'estado_cuenta_id' => $estado->id,
                'numero_linea' => $linea->numeroLinea,
                'hash_linea' => hash('sha256', $contenido.'#'.$ocurrencias[$contenido]),
                'registrado_por' => $usuarioId,
            ];

            if (count($lote) >= self::TAMANO_LOTE) {
                $importadas += DB::table('movimientos_bancarios')->insertOrIgnore($lote);
                $lote = [];
            }
        }

        if ($lote !== []) {
            $importadas += DB::table('movimientos_bancarios')->insertOrIgnore($lote);
        }

        return [$importadas, $leidas - $importadas];
    }

    private function guardarArchivo(string $ruta, LayoutEstadoCuenta $layout, EstadoCuentaBancario $estado): string
    {
        $empresaUuid = (string) Empresa::query()->whereKey($estado->empresa_id)->value('uuid');
        $destino = "empresas/{$empresaUuid}/tesoreria/estados-cuenta/{$estado->uuid}.{$layout->formato->value}";
        $flujo = fopen($ruta, 'rb');
        if ($flujo !== false) {
            Storage::put($destino, $flujo);
            if (is_resource($flujo)) {
                fclose($flujo);
            }
        }

        return $destino;
    }

    private function validarMapeo(LayoutEstadoCuenta $layout): void
    {
        $mapeo = $layout->mapeo;
        foreach (['fecha_operacion', 'concepto'] as $obligatorio) {
            if (! isset($mapeo[$obligatorio])) {
                throw new ErrorTesoreria("El layout no define la columna [{$obligatorio}].", 'tesoreria.layout_invalido');
            }
        }
        if (! isset($mapeo['monto']) && ! isset($mapeo['cargo'], $mapeo['abono'])) {
            throw new ErrorTesoreria('El layout debe definir [monto] o las columnas [cargo] y [abono].', 'tesoreria.layout_invalido');
        }
    }
}
