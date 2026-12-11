<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Acciones\InstalarMediosPagoBase;
use App\Dominios\Pagos\Datos\SolicitudPago;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Pagos\Enums\EstadoImportacionPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\FilaImportacionPago;
use App\Dominios\Pagos\Modelos\ImportacionPago;
use App\Dominios\Pagos\Modelos\MedioPago;
use App\Dominios\Pagos\Trabajos\ProcesarImportacionPagos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Importación masiva de pagos (descuento de nómina) desde CSV/XLSX:
 *  1. previsualizar(): lee y valida cada fila (contrato, monto decimal > 0 con ≤ 2 decimales, fecha),
 *     guarda las filas y devuelve el resumen. Re-subir el MISMO archivo (sha256) devuelve la misma
 *     importación (idempotente).
 *  2. confirmar(): encola lotes en la cola 'pagos' con progreso (procesadas / total_filas).
 *  3. Cada fila procesable crea un pago canal nómina idempotente por (importación, fila):
 *     contrato no reconocido → pago en_revision (nunca se pierde); monto/fecha ilegibles → la fila
 *     se marca con error y no genera pago (no hay importe que registrar).
 */
final class ServicioImportacionPagos
{
    public const LOTE = 200;

    public function __construct(
        private readonly LectorArchivoPagos $lector,
        private readonly ServicioPagos $pagos,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function previsualizar(string $rutaLocal, string $nombreArchivo, User $usuario, string $medioCodigo = 'descuento_nomina', string $operacion = 'pago_contrato'): ImportacionPago
    {
        $formato = strtolower(pathinfo($nombreArchivo, PATHINFO_EXTENSION));
        if (! in_array($formato, ['csv', 'xlsx'], true)) {
            throw new ErrorPago('formato_invalido', 'Solo se aceptan archivos CSV o XLSX.');
        }
        $hash = (string) hash_file('sha256', $rutaLocal);
        /** @var ImportacionPago|null $existente */
        $existente = ImportacionPago::query()->where('hash_archivo', $hash)->first();
        if ($existente !== null) {
            return $existente;
        }
        /** @var MedioPago|null $medio */
        $medio = MedioPago::query()->where('codigo', $medioCodigo)->where('activo', true)->first();
        if ($medio === null) {
            app(InstalarMediosPagoBase::class)->ejecutar();
            $medio = MedioPago::query()->where('codigo', $medioCodigo)->where('activo', true)->first()
                ?? throw new ErrorPago('medio_invalido', "El medio de pago {$medioCodigo} no existe o está inactivo.");
        }
        if ($medio->requiere_caja) {
            throw new ErrorPago('medio_invalido', 'Un medio de caja no se importa por archivo.');
        }

        $filas = [];
        foreach ($this->lector->leer($rutaLocal, $formato) as $linea => $fila) {
            $filas[$linea] = $fila;
        }
        $contratos = array_values(array_unique(array_filter(array_map(fn ($f) => $f['numero_contrato'] !== null ? strtoupper($f['numero_contrato']) : null, $filas))));
        $creditos = [];
        foreach (array_chunk($contratos, 1000) as $lote) {
            $creditos += Credito::query()->whereIn('numero_contrato', $lote)->pluck('id', 'numero_contrato')->all();
        }

        return DB::transaction(function () use ($filas, $creditos, $hash, $formato, $nombreArchivo, $medio, $operacion, $usuario, $rutaLocal) {
            $ruta = AlmacenDocumentos::ruta('pagos', 'importaciones', $hash.'.'.$formato);
            $disco = (string) config('documentos.disco', 'local');
            $importacion = ImportacionPago::query()->create([
                'nombre_archivo' => mb_substr(basename($nombreArchivo), 0, 255),
                'hash_archivo' => $hash,
                'formato' => $formato,
                'ruta_archivo' => $ruta,
                'medio_pago_id' => $medio->id,
                'operacion' => $operacion,
                'estado' => EstadoImportacionPago::Validada,
                'creado_por' => $usuario->id,
            ]);
            $validas = 0;
            $invalidas = 0;
            $total = Decimal::monto(0);
            $registros = [];
            foreach ($filas as $linea => $f) {
                [$monto, $fecha, $errores] = $this->validar($f);
                $contrato = $f['numero_contrato'] !== null ? mb_substr(strtoupper($f['numero_contrato']), 0, 40) : null;
                $creditoId = $contrato !== null ? ($creditos[$contrato] ?? null) : null;
                if ($contrato === null) {
                    $errores[] = 'contrato_requerido';
                } elseif ($creditoId === null) {
                    $errores[] = 'contrato_no_encontrado';
                }
                $errores === [] ? $validas++ : $invalidas++;
                if ($monto !== null) {
                    $total = $total->plus($monto);
                }
                $registros[] = [
                    'empresa_id' => $importacion->empresa_id,
                    'importacion_id' => $importacion->id,
                    'numero_fila' => (int) $linea,
                    'numero_contrato' => $contrato,
                    'monto_texto' => $f['monto'] !== null ? mb_substr($f['monto'], 0, 40) : null,
                    'monto' => $monto !== null ? (string) $monto : null,
                    'fecha' => $fecha?->toDateString(),
                    'referencia' => $f['referencia'] !== null ? mb_substr($f['referencia'], 0, 100) : null,
                    'credito_id' => $creditoId,
                    'valida' => $errores === [],
                    'errores' => $errores === [] ? null : json_encode($errores),
                ];
            }
            foreach (array_chunk($registros, 500) as $lote) {
                FilaImportacionPago::query()->insert($lote);
            }
            $importacion->forceFill(['total_filas' => count($registros), 'filas_validas' => $validas, 'filas_invalidas' => $invalidas, 'monto_total' => $total])->save();
            $contenido = file_get_contents($rutaLocal);
            Storage::disk($disco)->put($ruta, $contenido === false ? '' : $contenido);
            DB::afterRollBack(fn () => Storage::disk($disco)->delete($ruta));
            $this->auditoria->registrar('pagos.importacion.validada', $importacion, null, [
                'archivo' => $importacion->nombre_archivo, 'hash' => $hash, 'filas' => count($registros), 'validas' => $validas, 'invalidas' => $invalidas, 'monto_total' => (string) $total,
            ]);

            return $importacion;
        });
    }

    /** Confirma y encola el procesamiento por lotes (idempotente: confirmar dos veces no duplica). */
    public function confirmar(string $uuid, User $usuario): ImportacionPago
    {
        $lotes = [];
        $importacion = DB::transaction(function () use ($uuid, $usuario, &$lotes) {
            /** @var ImportacionPago|null $importacion */
            $importacion = ImportacionPago::query()->where('uuid', $uuid)->lockForUpdate()->first();
            if ($importacion === null) {
                throw ErrorPago::noEncontrado('Importación');
            }
            if ($importacion->estado !== EstadoImportacionPago::Validada) {
                return $importacion;
            }
            // Filas sin importe/fecha legibles: se cierran sin pago (cuentan como procesadas).
            $fatales = FilaImportacionPago::query()->where('importacion_id', $importacion->id)->whereNull('procesada_en')
                ->where(fn ($q) => $q->whereNull('monto')->orWhereNull('fecha'))->update(['procesada_en' => CarbonImmutable::now()]);
            $importacion->forceFill([
                'estado' => EstadoImportacionPago::Aplicando,
                'confirmado_por' => $usuario->id,
                'confirmado_en' => CarbonImmutable::now(),
                'procesadas' => $fatales,
            ])->save();
            $this->auditoria->registrar('pagos.importacion.confirmada', $importacion, ['estado' => 'validada'], ['estado' => 'aplicando']);
            $ids = FilaImportacionPago::query()->where('importacion_id', $importacion->id)->whereNull('procesada_en')->orderBy('id')->pluck('id')->all();
            $lotes = array_chunk(array_map('intval', $ids), self::LOTE);
            if ($lotes === []) {
                $this->terminarSiCompleta($importacion->id);
            }

            return $importacion;
        });
        foreach ($lotes as $lote) {
            ProcesarImportacionPagos::dispatch($this->contexto->idRequerido(), $importacion->id, $lote, $usuario->id);
        }

        return $importacion->refresh();
    }

    /**
     * Procesa un lote de filas (job). Cada fila: pago idempotente + contadores en la misma transacción.
     *
     * @param  list<int>  $filaIds
     */
    public function procesarLote(int $importacionId, array $filaIds, ?User $usuario): void
    {
        /** @var ImportacionPago $importacion */
        $importacion = ImportacionPago::query()->findOrFail($importacionId);
        /** @var MedioPago $medio */
        $medio = MedioPago::query()->findOrFail($importacion->medio_pago_id);
        foreach ($filaIds as $filaId) {
            DB::transaction(function () use ($filaId, $importacion, $medio, $usuario) {
                /** @var FilaImportacionPago|null $fila */
                $fila = FilaImportacionPago::query()->whereKey($filaId)->lockForUpdate()->first();
                if ($fila === null || $fila->procesada_en !== null || $fila->monto === null || $fila->fecha === null) {
                    return;
                }
                $credito = $fila->credito_id !== null ? Credito::query()->whereKey($fila->credito_id)->value('uuid') : null;
                $resultado = $this->pagos->registrar(new SolicitudPago(
                    canal: CanalPago::Nomina,
                    monto: (string) $fila->monto,
                    fechaValor: $fila->fecha,
                    medioCodigo: $medio->codigo,
                    operador: $usuario,
                    creditoUuid: is_string($credito) ? $credito : null,
                    numeroContrato: $credito === null ? ($fila->numero_contrato ?? 'SIN CONTRATO') : null,
                    referencia: $fila->referencia,
                    operacion: $importacion->operacion,
                    importacionId: $importacion->id,
                    filaImportacion: $fila->numero_fila,
                ));
                $fila->forceFill(['pago_id' => $resultado->pago->id, 'procesada_en' => CarbonImmutable::now()])->save();
                $aplicada = $resultado->pago->estado->estaAplicado() ? 1 : 0;
                DB::update('UPDATE importaciones_pago SET procesadas = procesadas + 1, aplicadas = aplicadas + ?, en_revision = en_revision + ?, updated_at = now() WHERE id = ?', [$aplicada, 1 - $aplicada, $importacion->id]);
            });
        }
        $this->terminarSiCompleta($importacionId);
    }

    public function marcarFallida(int $importacionId, string $error): void
    {
        ImportacionPago::query()->whereKey($importacionId)->where('estado', EstadoImportacionPago::Aplicando->value)
            ->update(['estado' => EstadoImportacionPago::Fallida->value, 'error' => mb_substr($error, 0, 1000)]);
    }

    private function terminarSiCompleta(int $importacionId): void
    {
        DB::transaction(function () use ($importacionId) {
            /** @var ImportacionPago $importacion */
            $importacion = ImportacionPago::query()->whereKey($importacionId)->lockForUpdate()->firstOrFail();
            if ($importacion->estado === EstadoImportacionPago::Aplicando && $importacion->procesadas >= $importacion->total_filas) {
                $importacion->forceFill(['estado' => EstadoImportacionPago::Terminada, 'terminado_en' => CarbonImmutable::now()])->save();
                $this->auditoria->registrar('pagos.importacion.terminada', $importacion, ['estado' => 'aplicando'], [
                    'estado' => 'terminada', 'aplicadas' => $importacion->aplicadas, 'en_revision' => $importacion->en_revision,
                ]);
            }
        });
    }

    /**
     * @param  array{numero_contrato: string|null, monto: string|null, fecha: string|null, referencia: string|null}  $f
     * @return array{0: BigDecimal|null, 1: CarbonImmutable|null, 2: list<string>}
     */
    private function validar(array $f): array
    {
        $errores = [];
        $monto = null;
        $texto = $f['monto'] !== null ? str_replace([',', '$', ' '], '', $f['monto']) : null;
        if ($texto === null || preg_match('/^\d{1,18}(\.\d{1,12})?$/', $texto) !== 1) {
            $errores[] = 'monto_invalido';
        } else {
            try {
                $valor = BigDecimal::of($texto);
                $monto = $valor->toScale(2, RoundingMode::Unnecessary);
                if (! $monto->isPositive()) {
                    $monto = null;
                    $errores[] = 'monto_no_positivo';
                }
            } catch (MathException) {
                $errores[] = 'monto_mas_de_dos_decimales';
            }
        }
        $fecha = self::fecha($f['fecha']);
        if ($fecha === null) {
            $errores[] = 'fecha_invalida';
        }

        return [$monto, $fecha, $errores];
    }

    private static function fecha(?string $texto): ?CarbonImmutable
    {
        if ($texto === null) {
            return null;
        }
        $t = substr(trim($texto), 0, 10);
        $formatos = ['/^\d{4}-\d{2}-\d{2}$/' => 'Y-m-d', '/^\d{2}\/\d{2}\/\d{4}$/' => 'd/m/Y', '/^\d{2}-\d{2}-\d{4}$/' => 'd-m-Y'];
        foreach ($formatos as $patron => $formato) {
            if (preg_match($patron, $t) !== 1) {
                continue;
            }
            try {
                $f = CarbonImmutable::createFromFormat('!'.$formato, $t);
            } catch (\Throwable) {
                return null;
            }

            return $f !== null && $f->format($formato) === $t ? $f : null;
        }

        return null;
    }
}
