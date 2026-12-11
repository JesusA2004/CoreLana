<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\EstadoConciliacion;
use App\Dominios\Tesoreria\Enums\MetodoConciliacion;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\ConciliacionBancaria;
use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Modelos\PartidaConciliacion;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Conciliación bancaria: liga movimientos bancarios con operaciones internas polimórficas.
 *
 * Reglas automáticas (en este orden, sobre movimientos pendientes):
 *  1. Referencia exacta (normalizada) + mismo sentido:
 *     - 1:1 si para (referencia, monto) hay exactamente un movimiento y una operación;
 *     - 1:N si un solo movimiento suma exactamente las operaciones restantes de esa referencia;
 *     - N:1 si varios movimientos suman exactamente la única operación restante;
 *     - cualquier otro caso con candidatos (montos repetidos o que no cuadran) ⇒ EXCEPCIÓN.
 *  2. Monto exacto + fecha dentro de ± tolerancia (configuracion_tesoreria) + mismo sentido; si
 *     ambos traen referencia y difieren, no son candidatos. Concilia solo si el movimiento tiene un
 *     único candidato y ese candidato no lo reclama otro movimiento; si no ⇒ EXCEPCIÓN.
 * Nunca se elige en silencio entre varios candidatos. Las excepciones se resuelven con
 * conciliación manual (permiso propio, auditada). Deshacer desactiva partidas (auditado).
 */
final class ConciliadorBancario
{
    /** Días hacia atrás/adelante en que se buscan operaciones candidatas por referencia exacta. */
    public const DIAS_BUSQUEDA_REFERENCIA = 45;

    public function __construct(
        private readonly RegistroFuentesConciliacion $fuentes,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @return array{conciliaciones: int, excepciones: int, pendientes: int}
     */
    public function ejecutarAutomatica(CuentaBancaria $cuenta, ?CarbonImmutable $desde = null, ?CarbonImmutable $hasta = null): array
    {
        return DB::transaction(function () use ($cuenta, $desde, $hasta) {
            /** @var CuentaBancaria $cuenta */
            $cuenta = CuentaBancaria::query()->lockForUpdate()->findOrFail($cuenta->id);
            $tolerancia = ConfiguracionTesoreria::actual()->tolerancia_dias_conciliacion;

            $movimientos = $this->pendientesDeConciliar($cuenta, $desde, $hasta)->orderBy('fecha_valor')->orderBy('id')->get()->all();
            $movimientos = array_values($movimientos);
            if ($movimientos === []) {
                return ['conciliaciones' => 0, 'excepciones' => 0, 'pendientes' => 0];
            }

            $fechas = array_map(fn (MovimientoBancario $m) => $m->fecha_valor, $movimientos);
            // Ventana amplia para la regla de referencia (la de monto+fecha aplica su propia tolerancia por par).
            $holgura = max($tolerancia, self::DIAS_BUSQUEDA_REFERENCIA);
            $ventanaDesde = min($fechas)->subDays($holgura);
            $ventanaHasta = max($fechas)->addDays($holgura);
            $operaciones = $this->operacionesLibres($this->fuentes->candidatas($cuenta->id, $ventanaDesde, $ventanaHasta));

            $resultado = ['conciliaciones' => 0, 'excepciones' => 0];
            /** @var array<int, true> $resueltos ids de movimientos ya conciliados o en excepción en esta corrida */
            $resueltos = [];
            /** @var array<string, true> $usadas */
            $usadas = [];

            $this->reglaReferencia($cuenta, $movimientos, $operaciones, $resueltos, $usadas, $resultado);
            $this->reglaMontoFecha($cuenta, $movimientos, $operaciones, $tolerancia, $resueltos, $usadas, $resultado);

            return $resultado + ['pendientes' => count($movimientos) - count($resueltos)];
        });
    }

    /**
     * @param  list<MovimientoBancario>  $movimientos
     * @param  array<string, OperacionConciliable>  $operaciones
     * @param  array<int, true>  $resueltos
     * @param  array<string, true>  $usadas
     * @param  array{conciliaciones: int, excepciones: int}  $resultado
     */
    private function reglaReferencia(CuentaBancaria $cuenta, array $movimientos, array $operaciones, array &$resueltos, array &$usadas, array &$resultado): void
    {
        $movsPorRef = [];
        foreach ($movimientos as $m) {
            if ($m->referencia_normalizada !== null) {
                $movsPorRef[$m->referencia_normalizada.'|'.$m->sentido()->value][] = $m;
            }
        }
        $opsPorRef = [];
        foreach ($operaciones as $op) {
            $ref = MovimientoBancario::normalizarReferencia($op->referencia);
            if ($ref !== null) {
                $opsPorRef[$ref.'|'.$op->sentido->value][] = $op;
            }
        }

        foreach ($movsPorRef as $clave => $grupo) {
            $ops = $opsPorRef[$clave] ?? [];
            if ($ops === []) {
                continue;
            }

            // 1:1 por (referencia, monto).
            $movsPorMonto = [];
            foreach ($grupo as $m) {
                $movsPorMonto[(string) $m->monto()][] = $m;
            }
            $opsPorMonto = [];
            foreach ($ops as $op) {
                $opsPorMonto[(string) $op->monto->toScale(2)][] = $op;
            }
            foreach ($movsPorMonto as $monto => $movsMonto) {
                $opsMonto = $opsPorMonto[$monto] ?? [];
                if (count($movsMonto) === 1 && count($opsMonto) === 1) {
                    $this->conciliar($cuenta, MetodoConciliacion::Referencia, $movsMonto, $opsMonto, null);
                    $resueltos[$movsMonto[0]->id] = true;
                    $usadas[$opsMonto[0]->clave()] = true;
                    $resultado['conciliaciones']++;
                } elseif ($opsMonto !== []) {
                    foreach ($movsMonto as $m) {
                        $this->excepcion($cuenta, $m, MetodoConciliacion::Referencia, 'Varias operaciones o movimientos con la misma referencia y monto.', $opsMonto);
                        $resueltos[$m->id] = true;
                        $resultado['excepciones']++;
                    }
                    foreach ($opsMonto as $op) {
                        $usadas[$op->clave()] = true;
                    }
                }
            }

            $restMovs = array_values(array_filter($grupo, fn (MovimientoBancario $m) => ! isset($resueltos[$m->id])));
            $restOps = array_values(array_filter($ops, fn (OperacionConciliable $o) => ! isset($usadas[$o->clave()])));
            if ($restMovs === [] || $restOps === []) {
                continue;
            }

            $sumaMovs = Decimal::sumar(array_map(fn (MovimientoBancario $m) => $m->monto(), $restMovs));
            $sumaOps = Decimal::sumar(array_map(fn (OperacionConciliable $o) => $o->monto, $restOps));
            $cuadra = $sumaMovs->isEqualTo($sumaOps);

            if ($cuadra && (count($restMovs) === 1 || count($restOps) === 1)) {
                $this->conciliar($cuenta, MetodoConciliacion::Referencia, $restMovs, $restOps, null);
                $resultado['conciliaciones']++;
            } else {
                foreach ($restMovs as $m) {
                    $this->excepcion($cuenta, $m, MetodoConciliacion::Referencia, $cuadra
                        ? 'La referencia agrupa varios movimientos y varias operaciones: requiere decisión manual.'
                        : 'La referencia coincide pero los montos no cuadran.', $restOps);
                    $resultado['excepciones']++;
                }
            }
            foreach ($restMovs as $m) {
                $resueltos[$m->id] = true;
            }
            foreach ($restOps as $op) {
                $usadas[$op->clave()] = true;
            }
        }
    }

    /**
     * @param  list<MovimientoBancario>  $movimientos
     * @param  array<string, OperacionConciliable>  $operaciones
     * @param  array<int, true>  $resueltos
     * @param  array<string, true>  $usadas
     * @param  array{conciliaciones: int, excepciones: int}  $resultado
     */
    private function reglaMontoFecha(CuentaBancaria $cuenta, array $movimientos, array $operaciones, int $tolerancia, array &$resueltos, array &$usadas, array &$resultado): void
    {
        $candidatos = [];
        $reclamos = [];
        foreach ($movimientos as $m) {
            if (isset($resueltos[$m->id])) {
                continue;
            }
            $candidatos[$m->id] = [];
            foreach ($operaciones as $op) {
                if (isset($usadas[$op->clave()]) || $op->sentido !== $m->sentido() || ! $op->monto->isEqualTo($m->monto())) {
                    continue;
                }
                if (abs($op->fecha->diffInDays($m->fecha_valor, false)) > $tolerancia) {
                    continue;
                }
                $refOp = MovimientoBancario::normalizarReferencia($op->referencia);
                if ($refOp !== null && $m->referencia_normalizada !== null && $refOp !== $m->referencia_normalizada) {
                    continue;
                }
                $candidatos[$m->id][] = $op;
                $reclamos[$op->clave()][] = $m->id;
            }
        }

        foreach ($movimientos as $m) {
            $lista = $candidatos[$m->id] ?? [];
            if ($lista === []) {
                continue;
            }
            if (count($lista) === 1 && count($reclamos[$lista[0]->clave()]) === 1) {
                $this->conciliar($cuenta, MetodoConciliacion::MontoFecha, [$m], $lista, null);
                $usadas[$lista[0]->clave()] = true;
                $resultado['conciliaciones']++;
            } else {
                $this->excepcion($cuenta, $m, MetodoConciliacion::MontoFecha, count($lista) > 1
                    ? 'Varias operaciones con el mismo monto dentro de la ventana de fechas.'
                    : 'La operación candidata coincide también con otro movimiento.', $lista);
                $resultado['excepciones']++;
            }
            $resueltos[$m->id] = true;
        }
    }

    /**
     * Conciliación manual (permiso tesoreria.conciliacion.conciliar_manual): N movimientos ↔ M
     * operaciones de la misma cuenta y sentido, con sumas exactamente iguales. Resuelve las
     * excepciones abiertas de esos movimientos.
     *
     * @param  list<string>  $movimientosUuid
     * @param  list<array{tipo: string, uuid: string}>  $operacionesRef
     */
    public function conciliarManual(array $movimientosUuid, array $operacionesRef, int $usuarioId, ?string $motivo = null): ConciliacionBancaria
    {
        if ($movimientosUuid === [] || $operacionesRef === []) {
            throw new ErrorTesoreria('Indique al menos un movimiento y una operación.', 'tesoreria.conciliacion_incompleta');
        }

        return DB::transaction(function () use ($movimientosUuid, $operacionesRef, $usuarioId, $motivo) {
            $movimientos = MovimientoBancario::query()->whereIn('uuid', array_unique($movimientosUuid))->orderBy('id')->get();
            if ($movimientos->count() !== count(array_unique($movimientosUuid))) {
                throw new ErrorTesoreria('Algún movimiento no existe en la empresa.', 'tesoreria.movimiento_inexistente', 404);
            }
            $cuentaIds = $movimientos->pluck('cuenta_bancaria_id')->unique();
            if ($cuentaIds->count() !== 1) {
                throw new ErrorTesoreria('Todos los movimientos deben ser de la misma cuenta bancaria.', 'tesoreria.conciliacion_cuentas_distintas');
            }
            /** @var CuentaBancaria $cuenta */
            $cuenta = CuentaBancaria::query()->lockForUpdate()->findOrFail($cuentaIds->first());

            $conciliados = DB::table('partidas_conciliacion')->whereIn('movimiento_bancario_id', $movimientos->modelKeys())->where('activa', true)->where('lado', 'movimiento')->exists();
            if ($conciliados) {
                throw new ErrorTesoreria('Algún movimiento ya está conciliado.', 'tesoreria.movimiento_conciliado', 409);
            }

            $sentido = $movimientos->first()?->sentido();
            $ops = [];
            foreach ($operacionesRef as $ref) {
                $op = $this->fuentes->buscar($ref['tipo'], $ref['uuid'])
                    ?? throw new ErrorTesoreria("La operación {$ref['tipo']} {$ref['uuid']} no existe o no es conciliable.", 'tesoreria.operacion_inexistente', 404);
                if ($op->cuentaBancariaId !== $cuenta->id) {
                    throw new ErrorTesoreria("La operación {$ref['tipo']} {$ref['uuid']} no afecta esta cuenta bancaria.", 'tesoreria.operacion_otra_cuenta');
                }
                $ops[$op->clave()] = $op;
            }
            if ($this->operacionesLibres($ops) !== $ops) {
                throw new ErrorTesoreria('Alguna operación ya está conciliada.', 'tesoreria.operacion_conciliada', 409);
            }
            foreach ($movimientos as $m) {
                if ($m->sentido() !== $sentido) {
                    throw new ErrorTesoreria('Los movimientos deben tener el mismo sentido (cargo o abono).', 'tesoreria.sentido_distinto');
                }
            }
            foreach ($ops as $op) {
                if ($op->sentido !== $sentido) {
                    throw new ErrorTesoreria('Las operaciones deben tener el mismo sentido que los movimientos.', 'tesoreria.sentido_distinto');
                }
            }

            $conciliacion = $this->conciliar($cuenta, MetodoConciliacion::Manual, array_values($movimientos->all()), array_values($ops), $usuarioId, $motivo);

            ConciliacionBancaria::query()
                ->whereIn('movimiento_bancario_id', $movimientos->modelKeys())
                ->where('estado', EstadoConciliacion::Excepcion->value)
                ->update(['estado' => EstadoConciliacion::Resuelta->value, 'resuelta_por_conciliacion_id' => $conciliacion->id, 'updated_at' => now()]);

            return $conciliacion;
        });
    }

    public function deshacer(ConciliacionBancaria $conciliacion, string $motivo, int $usuarioId): ConciliacionBancaria
    {
        return DB::transaction(function () use ($conciliacion, $motivo, $usuarioId) {
            CuentaBancaria::query()->lockForUpdate()->findOrFail($conciliacion->cuenta_bancaria_id);
            /** @var ConciliacionBancaria $conciliacion */
            $conciliacion = ConciliacionBancaria::query()->with('partidas')->lockForUpdate()->findOrFail($conciliacion->id);
            if ($conciliacion->estado !== EstadoConciliacion::Conciliado) {
                throw new ErrorTesoreria('Solo se deshace una conciliación vigente.', 'tesoreria.conciliacion_no_vigente', 409);
            }

            PartidaConciliacion::query()->where('conciliacion_id', $conciliacion->id)->where('activa', true)->update(['activa' => false, 'updated_at' => now()]);
            $conciliacion->estado = EstadoConciliacion::Deshecha;
            $conciliacion->deshecha_por = $usuarioId;
            $conciliacion->deshecha_en = CarbonImmutable::now();
            $conciliacion->motivo = mb_substr($motivo, 0, 500);
            $conciliacion->save();

            $operaciones = $conciliacion->partidas->where('lado', 'operacion')->map(fn (PartidaConciliacion $p) => ['tipo' => $p->operacion_tipo, 'uuid' => $p->operacion_uuid])->values()->all();
            $this->auditoria->registrar('tesoreria.conciliacion.deshecha', $conciliacion, ['estado' => EstadoConciliacion::Conciliado->value], [
                'estado' => EstadoConciliacion::Deshecha->value, 'motivo' => $motivo, 'operaciones' => $operaciones,
            ]);
            $this->outbox->registrar('tesoreria.conciliacion_deshecha', 'conciliacion_bancaria', $conciliacion->id, [
                'conciliacion_uuid' => $conciliacion->uuid, 'operaciones' => $operaciones,
            ]);

            return $conciliacion;
        });
    }

    /**
     * Movimientos sin conciliación vigente ni excepción abierta.
     *
     * @return Builder<MovimientoBancario>
     */
    public function pendientesDeConciliar(?CuentaBancaria $cuenta = null, ?CarbonImmutable $desde = null, ?CarbonImmutable $hasta = null): Builder
    {
        return MovimientoBancario::query()
            ->when($cuenta !== null, fn (Builder $q) => $q->where('cuenta_bancaria_id', $cuenta?->id))
            ->when($desde !== null, fn (Builder $q) => $q->where('fecha_valor', '>=', $desde?->toDateString()))
            ->when($hasta !== null, fn (Builder $q) => $q->where('fecha_valor', '<=', $hasta?->toDateString()))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('partidas_conciliacion as p')
                ->whereColumn('p.movimiento_bancario_id', 'movimientos_bancarios.id')->where('p.activa', true)->where('p.lado', 'movimiento'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('conciliaciones_bancarias as c')
                ->whereColumn('c.movimiento_bancario_id', 'movimientos_bancarios.id')->where('c.estado', EstadoConciliacion::Excepcion->value));
    }

    /**
     * @return Builder<ConciliacionBancaria>
     */
    public function excepciones(?CuentaBancaria $cuenta = null): Builder
    {
        return ConciliacionBancaria::query()
            ->where('estado', EstadoConciliacion::Excepcion->value)
            ->when($cuenta !== null, fn (Builder $q) => $q->where('cuenta_bancaria_id', $cuenta?->id));
    }

    /**
     * ¿La operación interna ya está conciliada? (para Pagos/Desembolsos/Caja).
     */
    public function conciliacionDeOperacion(string $tipo, string $uuid): ?ConciliacionBancaria
    {
        $id = PartidaConciliacion::query()->where('lado', 'operacion')->where('operacion_tipo', $tipo)->where('operacion_uuid', strtolower($uuid))->where('activa', true)->value('conciliacion_id');

        return $id !== null ? ConciliacionBancaria::query()->whereKey($id)->first() : null;
    }

    /**
     * @param  array<array-key, OperacionConciliable>  $operaciones
     * @return array<string, OperacionConciliable>
     */
    private function operacionesLibres(array $operaciones): array
    {
        $porClave = [];
        foreach ($operaciones as $op) {
            $porClave[$op->clave()] = $op;
        }
        if ($porClave === []) {
            return [];
        }

        $ocupadas = PartidaConciliacion::query()
            ->where('lado', 'operacion')
            ->where('activa', true)
            ->whereIn('operacion_uuid', array_map(fn (OperacionConciliable $o) => strtolower($o->uuid), $porClave))
            ->get(['operacion_tipo', 'operacion_uuid'])
            ->map(fn (PartidaConciliacion $p) => $p->operacion_tipo.'|'.strtolower((string) $p->operacion_uuid))
            ->all();

        return array_diff_key($porClave, array_flip($ocupadas));
    }

    /**
     * @param  list<MovimientoBancario>  $movimientos
     * @param  list<OperacionConciliable>  $operaciones
     */
    private function conciliar(CuentaBancaria $cuenta, MetodoConciliacion $metodo, array $movimientos, array $operaciones, ?int $usuarioId, ?string $motivo = null): ConciliacionBancaria
    {
        $totalMovs = Decimal::sumar(array_map(fn (MovimientoBancario $m) => $m->monto(), $movimientos));
        $totalOps = Decimal::sumar(array_map(fn (OperacionConciliable $o) => $o->monto, $operaciones))->toScale(2);
        if (! $totalMovs->isEqualTo($totalOps)) {
            throw new ErrorTesoreria("La suma de movimientos ({$totalMovs}) no es igual a la de operaciones ({$totalOps}).", 'tesoreria.conciliacion_descuadrada');
        }

        $conciliacion = ConciliacionBancaria::query()->create([
            'cuenta_bancaria_id' => $cuenta->id,
            'estado' => EstadoConciliacion::Conciliado,
            'metodo' => $metodo,
            'total_movimientos' => $totalMovs,
            'total_operaciones' => $totalOps,
            'conciliado_por' => $usuarioId,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
        ]);

        foreach ($movimientos as $m) {
            PartidaConciliacion::query()->create(['conciliacion_id' => $conciliacion->id, 'lado' => 'movimiento', 'movimiento_bancario_id' => $m->id, 'monto' => $m->monto()]);
        }
        foreach ($operaciones as $op) {
            PartidaConciliacion::query()->create([
                'conciliacion_id' => $conciliacion->id, 'lado' => 'operacion', 'operacion_tipo' => $op->tipo,
                'operacion_id' => $op->id, 'operacion_uuid' => strtolower($op->uuid), 'monto' => $op->monto->toScale(2),
            ]);
        }

        $carga = [
            'conciliacion_uuid' => $conciliacion->uuid,
            'cuenta_bancaria_uuid' => $cuenta->uuid,
            'metodo' => $metodo->value,
            'movimientos' => array_map(fn (MovimientoBancario $m) => ['uuid' => $m->uuid, 'monto' => (string) $m->monto(), 'fecha_valor' => $m->fecha_valor->toDateString()], $movimientos),
            'operaciones' => array_map(fn (OperacionConciliable $o) => ['tipo' => $o->tipo, 'uuid' => $o->uuid, 'monto' => (string) $o->monto->toScale(2)], $operaciones),
        ];
        $this->auditoria->registrar('tesoreria.conciliacion.'.($metodo === MetodoConciliacion::Manual ? 'manual' : 'automatica'), $conciliacion, null, $carga);
        $this->outbox->registrar('tesoreria.movimiento_conciliado', 'conciliacion_bancaria', $conciliacion->id, $carga);

        return $conciliacion;
    }

    /**
     * @param  list<OperacionConciliable>  $candidatos
     */
    private function excepcion(CuentaBancaria $cuenta, MovimientoBancario $movimiento, MetodoConciliacion $metodo, string $motivo, array $candidatos): void
    {
        $excepcion = ConciliacionBancaria::query()->create([
            'cuenta_bancaria_id' => $cuenta->id,
            'estado' => EstadoConciliacion::Excepcion,
            'metodo' => $metodo,
            'movimiento_bancario_id' => $movimiento->id,
            'motivo_excepcion' => $motivo,
            'candidatos' => array_map(fn (OperacionConciliable $o) => $o->aArreglo(), $candidatos),
            'total_movimientos' => $movimiento->monto(),
            'total_operaciones' => BigDecimal::zero(),
        ]);
        $this->auditoria->registrar('tesoreria.conciliacion.excepcion', $excepcion, null, ['movimiento_uuid' => $movimiento->uuid, 'motivo' => $motivo, 'candidatos' => count($candidatos)]);
    }
}
