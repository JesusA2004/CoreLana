<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use App\Dominios\Migracion\Enums\EstadoFila;
use App\Dominios\Migracion\Enums\EstadoLote;
use App\Dominios\Migracion\Enums\TipoFuente;
use App\Dominios\Migracion\Excepciones\ErrorMigracion;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\HistorialLoteMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Permisos;
use App\Dominios\Migracion\Procesadores\ProcesadorCartera;
use App\Dominios\Migracion\Procesadores\ProcesadorEmpleados;
use App\Dominios\Migracion\Procesadores\ProcesadorFuente;
use App\Dominios\Migracion\Procesadores\ProcesadorReferencia;
use App\Dominios\Migracion\Trabajos\ProcesarLoteMigracion;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Flujo de un lote de migración (docs/migracion.md §4):
 *
 *   cargar → validar → simular (ensayo en transacción revertida + conciliación) → autorizar (otra
 *   persona) → aplicar (por fila, idempotente, en cola) → conciliación al centavo → [revertir].
 *
 * Cada etapa pesada corre en el trabajo ProcesarLoteMigracion (cola «operaciones») con avance visible
 * (progreso_procesadas / progreso_total). Toda transición queda en historial_lotes_migracion y
 * auditoría. El estado del lote es una máquina explícita (EstadoLote).
 */
final class ServicioLotesMigracion
{
    public const TAMANO_INSERCION = 500;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly LectorArchivoMigracion $lector,
        private readonly ConciliadorMigracion $conciliador,
    ) {}

    // ------------------------------------------------------------------ etapas solicitadas (API)

    /**
     * @param  array<string, UploadedFile>  $archivos  rol => archivo (Plantillas::archivos)
     */
    public function cargar(TipoFuente $tipo, array $archivos, ?string $fechaCorte, bool $crearUsuarios, User $usuario): LoteMigracion
    {
        $esperados = Plantillas::archivos($tipo);
        $faltan = array_diff(array_keys($esperados), array_keys($archivos));
        if ($faltan !== []) {
            throw new ErrorMigracion('archivos_incompletos', 'Faltan archivos para la fuente '.$tipo->value.': '.implode(', ', $faltan).'.', ['archivos' => array_values($faltan)]);
        }
        if ($tipo === TipoFuente::Cartera && $fechaCorte === null) {
            throw new ErrorMigracion('sin_fecha_corte', 'La cartera requiere la fecha de corte de los saldos.', ['fecha_corte' => ['Obligatoria.']]);
        }
        $huellas = [];
        foreach ($esperados as $rol => $registro) {
            $huellas[$rol] = (string) hash_file('sha256', (string) $archivos[$rol]->getRealPath());
        }
        $sha = count($huellas) === 1 ? (string) reset($huellas) : hash('sha256', implode('|', $huellas));

        return DB::transaction(function () use ($tipo, $archivos, $esperados, $huellas, $sha, $fechaCorte, $crearUsuarios, $usuario): LoteMigracion {
            /** @var LoteMigracion|null $existente */
            $existente = LoteMigracion::query()->where('tipo_fuente', $tipo->value)->where('archivo_sha256', $sha)
                ->where('estado', '<>', EstadoLote::Revertido->value)->first();
            if ($existente !== null) {
                return $existente; // el mismo archivo no se carga dos veces
            }
            $empresa = Empresa::query()->findOrFail($this->contexto->idRequerido());
            $lote = new LoteMigracion([
                'tipo_fuente' => $tipo,
                'nombre_archivo' => mb_substr(implode(' + ', array_map(fn (UploadedFile $a) => $a->getClientOriginalName(), $archivos)), 0, 255),
                'archivo_sha256' => $sha,
                'archivos' => [],
                'fecha_corte' => $fechaCorte,
                'estado' => EstadoLote::Cargando,
                'etapa_en_curso' => 'cargar',
                'crear_usuarios' => $crearUsuarios,
                'iniciado_por' => $usuario->id,
            ]);
            $lote->uuid = (string) Str::uuid7();
            $lista = [];
            foreach ($esperados as $rol => $registro) {
                $archivo = $archivos[$rol];
                $formato = strtolower($archivo->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
                $ruta = "empresas/{$empresa->uuid}/migracion/{$lote->uuid}/{$rol}.{$formato}";
                Storage::disk($this->disco())->put($ruta, (string) file_get_contents((string) $archivo->getRealPath()));
                $lista[] = ['rol' => $rol, 'nombre' => mb_substr($archivo->getClientOriginalName(), 0, 200), 'sha256' => $huellas[$rol], 'ruta' => $ruta, 'formato' => $formato];
            }
            $lote->archivos = $lista;
            $lote->save();
            $this->historial($lote, null, EstadoLote::Cargando, 'Archivo cargado', $usuario->id);
            $this->auditoria->registrar('migracion.lote.cargado', $lote, null, ['tipo' => $tipo->value, 'sha256' => $sha, 'fecha_corte' => $fechaCorte]);
            ProcesarLoteMigracion::dispatch($lote->empresa_id, $lote->id, 'cargar', $usuario->id);

            return $lote;
        });
    }

    public function validar(LoteMigracion $lote, User $usuario): LoteMigracion
    {
        return $this->solicitar($lote, 'validar', [EstadoLote::Cargado, EstadoLote::Validado, EstadoLote::ConErrores, EstadoLote::Simulado], $usuario);
    }

    public function simular(LoteMigracion $lote, User $usuario, bool $omitirErrores): LoteMigracion
    {
        if ($lote->estado === EstadoLote::ConErrores && ! $omitirErrores && $lote->autorizado_por === null) {
            throw new ErrorMigracion('lote_con_errores', 'El lote tiene filas con error: corríjalas y vuelva a validar, o simule omitiéndolas (omitir_errores).', null, 409);
        }
        if ($lote->estado === EstadoLote::ConErrores && $lote->filas_validas === 0) {
            throw new ErrorMigracion('sin_filas_validas', 'El lote no tiene filas válidas.', null, 409);
        }
        $lote->forceFill(['omitir_errores' => $omitirErrores])->save();

        return $this->solicitar($lote, 'simular', [EstadoLote::Validado, EstadoLote::ConErrores, EstadoLote::Simulado], $usuario);
    }

    public function autorizar(LoteMigracion $lote, User $autorizador): LoteMigracion
    {
        $this->autorizador->verificarAprobacion($autorizador, $lote->iniciado_por, Permisos::LOTE_AUTORIZAR, AmbitoOperacion::empresa($lote->empresa_id));

        return DB::transaction(function () use ($lote, $autorizador): LoteMigracion {
            $lote = $this->bloquear($lote);
            if ($lote->estado !== EstadoLote::Simulado) {
                throw new ErrorMigracion('requiere_simulacion', 'Solo se autoriza un lote simulado (revise antes la conciliación de la simulación).', ['estado' => $lote->estado->value], 409);
            }
            if ($autorizador->id === $lote->iniciado_por) {
                throw new ErrorMigracion('segregacion', 'Quien cargó el lote no puede autorizarlo.', null, 403);
            }
            $lote->forceFill(['autorizado_por' => $autorizador->id, 'autorizado_en' => Carbon::now()]);
            $this->transicion($lote, EstadoLote::Autorizado, 'Autorizado', $autorizador->id);
            $this->auditoria->registrar('migracion.lote.autorizado', $lote, null, ['autorizado_por' => $autorizador->uuid]);

            return $lote;
        });
    }

    public function aplicar(LoteMigracion $lote, User $usuario): LoteMigracion
    {
        if ($lote->estado === EstadoLote::Aplicado) {
            return $lote; // idempotente
        }
        if ($lote->autorizado_por === null) {
            throw new ErrorMigracion('requiere_autorizacion', 'El lote debe estar autorizado por otra persona antes de aplicarse.', null, 409);
        }

        return $this->solicitar($lote, 'aplicar', [EstadoLote::Autorizado, EstadoLote::ConErrores], $usuario);
    }

    /**
     * Reconciliación de revisión (después de aplicar; se puede repetir).
     *
     * @return array{creditos: int, con_diferencia: int, diferencia_total: string}
     */
    public function conciliar(LoteMigracion $lote): array
    {
        if ($lote->tipo_fuente !== TipoFuente::Cartera || $lote->estado !== EstadoLote::Aplicado) {
            throw new ErrorMigracion('conciliacion_no_disponible', 'La conciliación de revisión es para lotes de cartera aplicados.', null, 409);
        }

        return DB::transaction(fn () => $this->conciliador->guardar($lote, 'revision', $this->conciliador->calcular($lote)));
    }

    public function revertir(LoteMigracion $lote, User $usuario, string $motivo): LoteMigracion
    {
        return DB::transaction(function () use ($lote, $usuario, $motivo): LoteMigracion {
            $lote = $this->bloquear($lote);
            if ($lote->estado === EstadoLote::Revertido) {
                return $lote;
            }
            if ($lote->estado !== EstadoLote::Aplicado) {
                throw new ErrorMigracion('reversion_no_permitida', 'Solo se revierte un lote aplicado.', ['estado' => $lote->estado->value], 409);
            }
            $procesador = $this->procesador($lote->tipo_fuente);
            $bloqueos = $procesador->bloqueosReversion($lote);
            if ($bloqueos !== []) {
                throw new ErrorMigracion('reversion_bloqueada', 'El lote no se puede revertir: hubo operaciones posteriores a la migración.', ['motivos' => array_slice($bloqueos, 0, 200), 'total' => count($bloqueos)], 409);
            }
            $procesador->revertir($lote, $usuario, $motivo);
            FilaMigracion::query()->where('lote_id', $lote->id)->where('estado', EstadoFila::Aplicada->value)->update(['estado' => EstadoFila::Revertida->value, 'updated_at' => Carbon::now()]);
            $lote->forceFill(['revertido_por' => $usuario->id, 'revertido_en' => Carbon::now(), 'motivo_reversion' => mb_substr($motivo, 0, 500)]);
            $this->transicion($lote, EstadoLote::Revertido, $motivo, $usuario->id);
            $this->auditoria->registrar('migracion.lote.revertido', $lote, ['estado' => 'aplicado'], ['estado' => 'revertido'], ['motivo' => $motivo]);
            $this->outbox->registrar('migracion.lote_revertido', 'lote_migracion', $lote->id, ['lote_uuid' => $lote->uuid, 'tipo' => $lote->tipo_fuente->value, 'motivo' => $motivo]);

            return $lote;
        });
    }

    // ------------------------------------------------------------------ ejecución de etapas (trabajo)

    public function ejecutarEtapa(int $loteId, string $etapa, int $usuarioId): void
    {
        /** @var LoteMigracion $lote */
        $lote = LoteMigracion::query()->findOrFail($loteId);
        /** @var User $usuario */
        $usuario = User::query()->findOrFail($usuarioId);
        try {
            match ($etapa) {
                'cargar' => $this->etapaCargar($lote, $usuario),
                'validar' => $this->etapaValidar($lote, $usuario),
                'simular' => $this->etapaSimular($lote, $usuario),
                'aplicar' => $this->etapaAplicar($lote, $usuario),
                default => throw new \LogicException("Etapa desconocida {$etapa}"),
            };
        } catch (Throwable $e) {
            // La falla queda en el lote (estado con_errores + error); no se reintenta a ciegas.
            $this->fallar($lote->fresh() ?? $lote, $etapa, $e, $usuarioId);
            report($e);
        }
    }

    private function etapaCargar(LoteMigracion $lote, User $usuario): void
    {
        $total = 0;
        $ahora = Carbon::now();
        foreach ($lote->archivos as $archivo) {
            $registro = Plantillas::archivos($lote->tipo_fuente)[$archivo['rol']];
            $local = $this->copiaLocal($archivo['ruta']);
            try {
                $buffer = [];
                foreach ($this->lector->leer($local, $archivo['formato'], $registro) as $numero => $campos) {
                    $clave = match ($registro) {
                        'empleado' => Normalizador::codigo($campos['codigo'] ?? null),
                        default => Normalizador::codigo($campos['contrato'] ?? null),
                    };
                    $buffer[] = [
                        'uuid' => (string) Str::uuid7(),
                        'empresa_id' => $lote->empresa_id,
                        'lote_id' => $lote->id,
                        'tipo_registro' => $registro,
                        'numero_fila' => $numero,
                        'clave' => $clave !== null ? mb_substr($clave, 0, 60) : null,
                        'datos' => Crypt::encryptString((string) json_encode($campos, JSON_UNESCAPED_UNICODE)),
                        'normalizado' => '{}',
                        'estado' => EstadoFila::Pendiente->value,
                        'errores' => '[]',
                        'advertencias' => '[]',
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                    if (count($buffer) >= self::TAMANO_INSERCION) {
                        DB::table('filas_migracion')->insertOrIgnore($buffer);
                        $total += count($buffer);
                        $buffer = [];
                        $this->progreso($lote, $total, 0);
                    }
                }
                if ($buffer !== []) {
                    DB::table('filas_migracion')->insertOrIgnore($buffer);
                    $total += count($buffer);
                }
            } finally {
                @unlink($local);
            }
        }
        DB::transaction(function () use ($lote, $total, $usuario): void {
            $lote = $this->bloquear($lote);
            $lote->forceFill(['filas_total' => $total, 'etapa_en_curso' => null, 'progreso_procesadas' => $total, 'progreso_total' => $total]);
            $this->transicion($lote, EstadoLote::Cargado, "{$total} filas en staging", $usuario->id);
        });
    }

    private function etapaValidar(LoteMigracion $lote, User $usuario): void
    {
        $this->progreso($lote, 0, $lote->filas_total);
        $this->procesador($lote->tipo_fuente)->validar($lote, new ResolutorMapeos);
        DB::transaction(function () use ($lote, $usuario): void {
            $lote = $this->bloquear($lote);
            $this->contar($lote);
            $lote->forceFill(['etapa_en_curso' => null, 'progreso_procesadas' => $lote->filas_total, 'error' => null]);
            $destino = $lote->filas_con_error > 0 ? EstadoLote::ConErrores : EstadoLote::Validado;
            $this->transicion($lote, $destino, "Validado: {$lote->filas_validas} válidas, {$lote->filas_con_error} con error", $usuario->id);
            $this->auditoria->registrar('migracion.lote.validado', $lote, null, ['validas' => $lote->filas_validas, 'con_error' => $lote->filas_con_error, 'advertencias' => $lote->filas_con_advertencia]);
        });
    }

    /**
     * Ensayo completo dentro de una transacción que SIEMPRE se revierte: crea todo, calcula la póliza
     * y la conciliación, y descarta. Los resultados se guardan después del rollback.
     */
    private function etapaSimular(LoteMigracion $lote, User $usuario): void
    {
        $procesador = $this->procesador($lote->tipo_fuente);
        $mapeos = new ResolutorMapeos;
        $fallas = [];
        $resumen = [];
        $conciliacion = [];
        DB::beginTransaction();
        try {
            foreach ($this->pendientes($lote, $procesador) as $fila) {
                try {
                    DB::transaction(fn () => $procesador->aplicarFila($lote, $fila, $usuario, $mapeos));
                } catch (Throwable $e) {
                    $fallas[$fila->id] = $this->mensaje($e);
                }
            }
            $resumen = $procesador->finalizar($lote, $usuario);
            if ($lote->tipo_fuente === TipoFuente::Cartera) {
                $conciliacion = $this->conciliador->calcular($lote, conCreditoId: false);
            }
        } finally {
            DB::rollBack();
        }
        $mapeos->olvidar();

        DB::transaction(function () use ($lote, $usuario, $fallas, $resumen, $conciliacion): void {
            $lote = $this->bloquear($lote);
            foreach ($fallas as $filaId => $mensaje) {
                FilaMigracion::query()->whereKey($filaId)->update([
                    'estado' => EstadoFila::ConError->value,
                    'errores' => json_encode([['campo' => 'simulacion', 'codigo' => 'falla_simulacion', 'mensaje' => $mensaje]], JSON_UNESCAPED_UNICODE),
                    'updated_at' => Carbon::now(),
                ]);
            }
            $resumenConciliacion = $lote->tipo_fuente === TipoFuente::Cartera ? $this->conciliador->guardar($lote, 'simulacion', $conciliacion) : null;
            $this->contar($lote);
            $lote->forceFill([
                'etapa_en_curso' => null,
                'simulado_en' => Carbon::now(),
                'resumen' => ['simulacion' => $resumen + ['fallas' => count($fallas), 'conciliacion' => $resumenConciliacion]],
            ]);
            $destino = $fallas !== [] && ! $lote->omitir_errores ? EstadoLote::ConErrores : EstadoLote::Simulado;
            $this->transicion($lote, $destino, 'Simulación: '.count($fallas).' fila(s) fallaron', $usuario->id);
            $this->auditoria->registrar('migracion.lote.simulado', $lote, null, ['fallas' => count($fallas), 'conciliacion' => $resumenConciliacion]);
        });
    }

    private function etapaAplicar(LoteMigracion $lote, User $usuario): void
    {
        $procesador = $this->procesador($lote->tipo_fuente);
        $mapeos = new ResolutorMapeos;
        $total = (int) FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', $procesador->tipoPrincipal())->count();
        $hechas = (int) FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', $procesador->tipoPrincipal())->where('estado', EstadoFila::Aplicada->value)->count();
        $fallas = 0;
        if ($lote->omitir_errores) {
            FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', $procesador->tipoPrincipal())->where('estado', EstadoFila::ConError->value)
                ->update(['estado' => EstadoFila::Omitida->value, 'updated_at' => Carbon::now()]);
        }
        foreach ($this->pendientes($lote, $procesador) as $fila) {
            try {
                DB::transaction(function () use ($lote, $fila, $procesador, $usuario, $mapeos): void {
                    /** @var FilaMigracion $bloqueada */
                    $bloqueada = FilaMigracion::query()->whereKey($fila->id)->lockForUpdate()->firstOrFail();
                    if ($bloqueada->estado !== EstadoFila::Valida) {
                        return; // aplicada por otra corrida
                    }
                    $procesador->aplicarFila($lote, $bloqueada, $usuario, $mapeos);
                });
                $hechas++;
            } catch (Throwable $e) {
                $fallas++;
                FilaMigracion::query()->whereKey($fila->id)->update([
                    'estado' => EstadoFila::ConError->value,
                    'errores' => json_encode([['campo' => 'aplicacion', 'codigo' => 'falla_aplicacion', 'mensaje' => $this->mensaje($e)]], JSON_UNESCAPED_UNICODE),
                    'updated_at' => Carbon::now(),
                ]);
                report($e);
            }
            if ($hechas % 50 === 0) {
                $this->progreso($lote, $hechas, $total);
            }
        }

        DB::transaction(function () use ($lote, $procesador, $usuario, $fallas): void {
            $lote = $this->bloquear($lote);
            $this->contar($lote);
            if ($fallas > 0) {
                $lote->forceFill(['etapa_en_curso' => null, 'error' => "{$fallas} fila(s) no se aplicaron; corrija y vuelva a aplicar (las aplicadas no se repiten)."]);
                $this->transicion($lote, EstadoLote::ConErrores, "Aplicación parcial: {$fallas} fila(s) con falla", $usuario->id);

                return;
            }
            $resumen = $procesador->finalizar($lote, $usuario);
            $conciliacion = $lote->tipo_fuente === TipoFuente::Cartera ? $this->conciliador->guardar($lote, 'aplicacion', $this->conciliador->calcular($lote)) : null;
            $lote->forceFill([
                'etapa_en_curso' => null,
                'error' => null,
                'aplicado_en' => Carbon::now(),
                'progreso_procesadas' => $lote->filas_aplicadas,
                'resumen' => ($lote->resumen ?? []) + ['aplicacion' => $resumen + ['conciliacion' => $conciliacion]],
            ]);
            $this->transicion($lote, EstadoLote::Aplicado, 'Aplicado', $usuario->id);
            $this->auditoria->registrar('migracion.lote.aplicado', $lote, null, ['filas_aplicadas' => $lote->filas_aplicadas, 'poliza_uuid' => $lote->poliza_uuid, 'conciliacion' => $conciliacion]);
            $this->outbox->registrar('migracion.lote_aplicado', 'lote_migracion', $lote->id, [
                'lote_uuid' => $lote->uuid,
                'tipo' => $lote->tipo_fuente->value,
                'fecha_corte' => $lote->fecha_corte?->toDateString(),
                'filas_aplicadas' => $lote->filas_aplicadas,
                'poliza_uuid' => $lote->poliza_uuid,
            ]);
        });
    }

    // ------------------------------------------------------------------ apoyo

    public function procesador(TipoFuente $tipo): ProcesadorFuente
    {
        return match ($tipo) {
            TipoFuente::Cartera => app(ProcesadorCartera::class),
            TipoFuente::Empleados => app(ProcesadorEmpleados::class),
            TipoFuente::Colocacion => new ProcesadorReferencia('colocacion'),
            TipoFuente::Cobranza => new ProcesadorReferencia('cobranza'),
        };
    }

    /**
     * @param  list<EstadoLote>  $permitidos
     */
    private function solicitar(LoteMigracion $lote, string $etapa, array $permitidos, User $usuario): LoteMigracion
    {
        return DB::transaction(function () use ($lote, $etapa, $permitidos, $usuario): LoteMigracion {
            $lote = $this->bloquear($lote);
            if ($lote->etapa_en_curso !== null) {
                throw new ErrorMigracion('en_proceso', "El lote ya tiene una etapa en curso ({$lote->etapa_en_curso}).", ['etapa' => $lote->etapa_en_curso], 409);
            }
            if (! in_array($lote->estado, $permitidos, true)) {
                throw new ErrorMigracion('etapa_no_permitida', "No se puede {$etapa} un lote en estado {$lote->estado->value}.", ['estado' => $lote->estado->value], 409);
            }
            if ($etapa === 'aplicar') {
                $this->transicion($lote, EstadoLote::Aplicando, 'Aplicación iniciada', $usuario->id);
            }
            $lote->forceFill(['etapa_en_curso' => $etapa, 'progreso_procesadas' => 0])->save();
            $this->auditoria->registrar("migracion.lote.{$etapa}_solicitado", $lote, null, ['estado' => $lote->estado->value]);
            ProcesarLoteMigracion::dispatch($lote->empresa_id, $lote->id, $etapa, $usuario->id);

            return $lote;
        });
    }

    /** @return iterable<FilaMigracion> */
    private function pendientes(LoteMigracion $lote, ProcesadorFuente $procesador): iterable
    {
        return FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', $procesador->tipoPrincipal())
            ->where('estado', EstadoFila::Valida->value)->orderBy('id')->lazyById(200);
    }

    private function bloquear(LoteMigracion $lote): LoteMigracion
    {
        /** @var LoteMigracion $l */
        $l = LoteMigracion::query()->whereKey($lote->id)->lockForUpdate()->firstOrFail();

        return $l;
    }

    private function transicion(LoteMigracion $lote, EstadoLote $destino, ?string $motivo, ?int $usuarioId): void
    {
        $origen = $lote->estado;
        if (! $origen->puedePasarA($destino)) {
            throw ErrorMigracion::transicionInvalida($origen->value, $destino->value);
        }
        $lote->forceFill(['estado' => $destino])->save();
        $this->historial($lote, $origen, $destino, $motivo, $usuarioId);
    }

    private function historial(LoteMigracion $lote, ?EstadoLote $origen, EstadoLote $destino, ?string $motivo, ?int $usuarioId): void
    {
        HistorialLoteMigracion::query()->create([
            'lote_id' => $lote->id,
            'estado_anterior' => $origen?->value,
            'estado_nuevo' => $destino->value,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'usuario_id' => $usuarioId,
            'ocurrido_en' => Carbon::now(),
        ]);
    }

    private function contar(LoteMigracion $lote): void
    {
        $c = DB::selectOne(
            "SELECT COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE estado IN ('valida','aplicada')) AS validas,
                    COUNT(*) FILTER (WHERE estado = 'con_error') AS con_error,
                    COUNT(*) FILTER (WHERE jsonb_array_length(advertencias) > 0) AS advertencias,
                    COUNT(*) FILTER (WHERE estado = 'aplicada') AS aplicadas
               FROM filas_migracion WHERE lote_id = ?",
            [$lote->id]
        );
        $lote->forceFill([
            'filas_total' => (int) $c->total,
            'filas_validas' => (int) $c->validas,
            'filas_con_error' => (int) $c->con_error,
            'filas_con_advertencia' => (int) $c->advertencias,
            'filas_aplicadas' => (int) $c->aplicadas,
        ]);
    }

    private function progreso(LoteMigracion $lote, int $hechas, int $total): void
    {
        DB::table('lotes_migracion')->where('id', $lote->id)->update(['progreso_procesadas' => $hechas, 'progreso_total' => $total, 'updated_at' => Carbon::now()]);
    }

    private function fallar(LoteMigracion $lote, string $etapa, Throwable $e, int $usuarioId): void
    {
        try {
            DB::transaction(function () use ($lote, $etapa, $e, $usuarioId): void {
                $lote = $this->bloquear($lote);
                $lote->forceFill(['etapa_en_curso' => null, 'error' => mb_substr("Falla en {$etapa}: ".$this->mensaje($e), 0, 1000)]);
                if ($lote->estado->puedePasarA(EstadoLote::ConErrores)) {
                    $this->transicion($lote, EstadoLote::ConErrores, "Falla en {$etapa}", $usuarioId);
                } else {
                    $lote->save();
                }
            });
        } catch (Throwable $interno) {
            report($interno);
        }
    }

    private function mensaje(Throwable $e): string
    {
        $m = $e->getMessage();
        if ($e instanceof ExcepcionApi && $e->detalles !== null) {
            $m .= ' '.json_encode($e->detalles, JSON_UNESCAPED_UNICODE);
        }

        return mb_substr($m, 0, 900);
    }

    private function disco(): string
    {
        return (string) config('documentos.disco', 'local');
    }

    private function copiaLocal(string $ruta): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'migr');
        if ($tmp === false) {
            throw new ErrorMigracion('archivo_ilegible', 'No se pudo preparar el archivo para lectura.');
        }
        $origen = Storage::disk($this->disco())->readStream($ruta);
        if (! is_resource($origen)) {
            throw new ErrorMigracion('archivo_ilegible', 'No se encontró el archivo del lote en el almacenamiento.');
        }
        $destino = fopen($tmp, 'wb');
        if ($destino === false) {
            throw new ErrorMigracion('archivo_ilegible', 'No se pudo preparar el archivo para lectura.');
        }
        stream_copy_to_stream($origen, $destino);
        fclose($origen);
        fclose($destino);

        return $tmp;
    }
}
