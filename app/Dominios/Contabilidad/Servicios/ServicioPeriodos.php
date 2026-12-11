<?php

namespace App\Dominios\Contabilidad\Servicios;

use App\Dominios\Contabilidad\Enums\AccionPeriodo;
use App\Dominios\Contabilidad\Enums\EstadoPeriodo;
use App\Dominios\Contabilidad\Enums\EstadoPoliza;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Excepciones\PeriodoNoDisponible;
use App\Dominios\Contabilidad\Modelos\CierreContable;
use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ciclo de vida de los periodos contables mensuales.
 *
 * Bloqueos: quien contabiliza toma FOR SHARE sobre la fila del periodo (muchas
 * contabilizaciones concurrentes); las transiciones toman FOR UPDATE, por lo que un
 * cierre espera a que terminen las contabilizaciones en curso y las siguientes ven el
 * periodo ya cerrado (y el trigger polizas_proteger las rechaza).
 */
final class ServicioPeriodos
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * Periodo que corresponde a una fecha contable. Si no existe y $crearSiNoExiste,
     * se abre automáticamente, salvo que exista un periodo POSTERIOR ya cerrado (no se
     * abren huecos en zona cerrada). Ver "Decisiones que requieren validación".
     */
    public function obtenerParaFecha(CarbonImmutable $fecha, bool $crearSiNoExiste = true, ?int $usuarioId = null): PeriodoContable
    {
        $periodo = PeriodoContable::query()->where('anio', $fecha->year)->where('mes', $fecha->month)->first();
        if ($periodo !== null) {
            return $periodo;
        }

        if (! $crearSiNoExiste) {
            throw new PeriodoNoDisponible("No existe el periodo contable {$fecha->format('Y-m')}.");
        }

        return $this->crear($fecha->year, $fecha->month, $usuarioId, false);
    }

    /**
     * Apertura explícita de un periodo (falla si ya existe).
     */
    public function abrir(int $anio, int $mes, ?int $usuarioId = null): PeriodoContable
    {
        return $this->crear($anio, $mes, $usuarioId, true);
    }

    public function iniciarCierre(PeriodoContable $periodo, ?int $usuarioId = null): PeriodoContable
    {
        return $this->transicionar($periodo, EstadoPeriodo::EnCierre, AccionPeriodo::InicioCierre, $usuarioId);
    }

    public function cancelarCierre(PeriodoContable $periodo, ?int $usuarioId = null, ?string $motivo = null): PeriodoContable
    {
        return $this->transicionar($periodo, EstadoPeriodo::Abierto, AccionPeriodo::CancelacionCierre, $usuarioId, motivo: $motivo);
    }

    /**
     * Cierra el periodo: exige estado en_cierre, ninguna póliza en borrador y la
     * balanza del periodo cuadrada (por moneda y en moneda base). Fija bloqueado_en.
     */
    public function cerrar(PeriodoContable $periodo, ?int $usuarioId = null): PeriodoContable
    {
        return DB::transaction(function () use ($periodo, $usuarioId) {
            $bloqueado = $this->bloquear($periodo);

            if ($bloqueado->estado !== EstadoPeriodo::EnCierre) {
                throw new ErrorContable("El periodo {$bloqueado->etiqueta()} debe estar en cierre para cerrarse.");
            }

            $borradores = Poliza::query()->where('periodo_id', $bloqueado->id)->where('estado', EstadoPoliza::Borrador)->count();
            if ($borradores > 0) {
                throw new ErrorContable("El periodo {$bloqueado->etiqueta()} tiene {$borradores} póliza(s) en borrador: contabilícelas o elimínelas antes de cerrar.");
            }

            $totales = $this->totalesDelPeriodo($bloqueado);
            if (! $totales['cuadrada']) {
                throw new ErrorContable("La balanza del periodo {$bloqueado->etiqueta()} no cuadra; no se puede cerrar.");
            }

            return $this->transicionar($bloqueado, EstadoPeriodo::Cerrado, AccionPeriodo::Cierre, $usuarioId, totales: $totales, yaBloqueado: true);
        });
    }

    /**
     * Reapertura de un periodo cerrado: acción excepcional, requiere motivo y quien la
     * autoriza (la verificación del permiso contabilidad.periodo.reabrir la hace el llamador
     * vía Autorizador). Solo se reabre el último periodo cerrado.
     */
    public function reabrir(PeriodoContable $periodo, string $motivo, int $autorizadoPor, ?int $usuarioId = null): PeriodoContable
    {
        if (trim($motivo) === '') {
            throw new ErrorContable('La reapertura de un periodo requiere motivo.');
        }

        return DB::transaction(function () use ($periodo, $motivo, $autorizadoPor, $usuarioId) {
            $bloqueado = $this->bloquear($periodo);

            if ($bloqueado->estado !== EstadoPeriodo::Cerrado) {
                throw new ErrorContable("El periodo {$bloqueado->etiqueta()} no está cerrado.");
            }

            $posteriorCerrado = PeriodoContable::query()
                ->where('fecha_inicio', '>', $bloqueado->fecha_inicio)
                ->where('estado', EstadoPeriodo::Cerrado)
                ->exists();
            if ($posteriorCerrado) {
                throw new ErrorContable('Solo se puede reabrir el último periodo cerrado; reabra primero los posteriores.');
            }

            return $this->transicionar($bloqueado, EstadoPeriodo::Abierto, AccionPeriodo::Reapertura, $usuarioId, $autorizadoPor, $motivo, yaBloqueado: true);
        });
    }

    /**
     * Totales del periodo (solo pólizas contabilizadas) por moneda y en moneda base.
     *
     * @return array{cuadrada: bool, polizas: int, base: array{cargos: string, abonos: string}, por_moneda: array<string, array{cargos: string, abonos: string}>}
     */
    public function totalesDelPeriodo(PeriodoContable $periodo): array
    {
        $filas = DB::select(
            "SELECT p.moneda,
                    SUM(p.cargo) AS cargos, SUM(p.abono) AS abonos,
                    SUM(CASE WHEN p.cargo > 0 THEN p.importe_moneda_base ELSE 0 END) AS cargos_base,
                    SUM(CASE WHEN p.abono > 0 THEN p.importe_moneda_base ELSE 0 END) AS abonos_base
               FROM partidas_contables p
               JOIN polizas po ON po.id = p.poliza_id
              WHERE po.empresa_id = ? AND po.periodo_id = ? AND po.estado = 'contabilizada'
              GROUP BY p.moneda
              ORDER BY p.moneda",
            [$periodo->empresa_id, $periodo->id]
        );

        $cuadrada = true;
        $cargosBase = BigDecimal::zero();
        $abonosBase = BigDecimal::zero();
        $porMoneda = [];
        foreach ($filas as $fila) {
            $cargos = BigDecimal::of((string) $fila->cargos);
            $abonos = BigDecimal::of((string) $fila->abonos);
            $cuadrada = $cuadrada && $cargos->isEqualTo($abonos);
            $cargosBase = $cargosBase->plus(BigDecimal::of((string) $fila->cargos_base));
            $abonosBase = $abonosBase->plus(BigDecimal::of((string) $fila->abonos_base));
            $porMoneda[(string) $fila->moneda] = ['cargos' => (string) $cargos, 'abonos' => (string) $abonos];
        }

        $polizas = Poliza::query()->where('periodo_id', $periodo->id)->where('estado', EstadoPoliza::Contabilizada)->count();

        return [
            'cuadrada' => $cuadrada && $cargosBase->isEqualTo($abonosBase),
            'polizas' => $polizas,
            'base' => ['cargos' => (string) $cargosBase->toScale(2), 'abonos' => (string) $abonosBase->toScale(2)],
            'por_moneda' => $porMoneda,
        ];
    }

    private function crear(int $anio, int $mes, ?int $usuarioId, bool $fallarSiExiste): PeriodoContable
    {
        if ($mes < 1 || $mes > 12 || $anio < 1900 || $anio > 9999) {
            throw new ErrorContable("Periodo inválido: {$anio}-{$mes}.");
        }

        return DB::transaction(function () use ($anio, $mes, $usuarioId, $fallarSiExiste) {
            $empresaId = $this->contexto->idRequerido();
            $inicio = CarbonImmutable::create($anio, $mes, 1);

            $posteriorCerrado = PeriodoContable::query()
                ->where('fecha_inicio', '>', $inicio->toDateString())
                ->where('estado', EstadoPeriodo::Cerrado)
                ->exists();
            if ($posteriorCerrado) {
                throw new PeriodoNoDisponible("No se puede abrir el periodo {$inicio->format('Y-m')}: existe un periodo posterior cerrado.");
            }

            $ahora = CarbonImmutable::now();
            $insertado = DB::selectOne(
                'INSERT INTO periodos_contables (uuid, empresa_id, anio, mes, fecha_inicio, fecha_fin, estado, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (empresa_id, anio, mes) DO NOTHING
                 RETURNING id',
                [(string) Str::uuid7(), $empresaId, $anio, $mes, $inicio->toDateString(), $inicio->endOfMonth()->toDateString(), EstadoPeriodo::Abierto->value, $ahora, $ahora]
            );

            if ($insertado === null && $fallarSiExiste) {
                throw new ErrorContable("El periodo {$inicio->format('Y-m')} ya existe.");
            }

            $periodo = PeriodoContable::query()->where('anio', $anio)->where('mes', $mes)->firstOrFail();

            if ($insertado !== null) {
                CierreContable::query()->create([
                    'periodo_id' => $periodo->id,
                    'accion' => AccionPeriodo::Apertura,
                    'estado_anterior' => null,
                    'estado_nuevo' => EstadoPeriodo::Abierto,
                    'usuario_id' => $usuarioId,
                ]);
                $this->auditoria->registrar('contabilidad.periodo.abrir', $periodo, null, ['periodo' => $periodo->etiqueta()], ['automatica' => ! $fallarSiExiste]);
            }

            return $periodo;
        });
    }

    /**
     * @param  array<string, mixed>|null  $totales
     */
    private function transicionar(
        PeriodoContable $periodo,
        EstadoPeriodo $destino,
        AccionPeriodo $accion,
        ?int $usuarioId,
        ?int $autorizadoPor = null,
        ?string $motivo = null,
        ?array $totales = null,
        bool $yaBloqueado = false,
    ): PeriodoContable {
        return DB::transaction(function () use ($periodo, $destino, $accion, $usuarioId, $autorizadoPor, $motivo, $totales, $yaBloqueado) {
            $bloqueado = $yaBloqueado ? $periodo : $this->bloquear($periodo);
            $origen = $bloqueado->estado;

            if (! $origen->puedeTransicionarA($destino)) {
                throw new ErrorContable("Transición de periodo no permitida: {$origen->value} -> {$destino->value}.");
            }

            $bloqueado->estado = $destino;
            $bloqueado->bloqueado_en = $destino === EstadoPeriodo::Cerrado ? CarbonImmutable::now() : null;
            $bloqueado->cerrado_por = $destino === EstadoPeriodo::Cerrado ? $usuarioId : null;
            $bloqueado->save();

            CierreContable::query()->create([
                'periodo_id' => $bloqueado->id,
                'accion' => $accion,
                'estado_anterior' => $origen,
                'estado_nuevo' => $destino,
                'usuario_id' => $usuarioId,
                'autorizado_por' => $autorizadoPor,
                'motivo' => $motivo,
                'totales' => $totales,
            ]);

            $this->auditoria->registrar(
                'contabilidad.periodo.'.$accion->value,
                $bloqueado,
                ['estado' => $origen->value],
                ['estado' => $destino->value],
                array_filter(['motivo' => $motivo, 'autorizado_por' => $autorizadoPor, 'totales' => $totales], fn ($v) => $v !== null),
            );

            return $bloqueado;
        });
    }

    private function bloquear(PeriodoContable $periodo): PeriodoContable
    {
        return PeriodoContable::query()->whereKey($periodo->id)->lockForUpdate()->firstOrFail();
    }
}
