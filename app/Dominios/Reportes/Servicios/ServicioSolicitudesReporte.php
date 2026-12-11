<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Enums\EstadoSolicitudReporte as E;
use App\Dominios\Reportes\Enums\FormatoReporte;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Dominios\Reportes\Modelos\VistaReporte;
use App\Dominios\Reportes\Trabajos\GenerarReporte;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de vida de las solicitudes de reporte: solicitar (validación por tipo, permiso por tipo,
 * diseño congelado, dedupe), semáforo de concurrencia por empresa y global (en BD, funciona con la cola
 * `database` local y con Redis), despacho en orden de llegada, cancelación, expiración y enlaces
 * temporales de descarga.
 */
final class ServicioSolicitudesReporte
{
    public function __construct(
        private readonly RegistroReportes $registro,
        private readonly ResolutorDiseno $resolutor,
        private readonly ConfiguracionReportes $config,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  array<string, mixed>  $parametros
     * @param  array<string, mixed>|null  $diseno  personalización puntual (sobre la vista)
     */
    public function solicitar(User $usuario, string $tipo, array $parametros, FormatoReporte $formato, ?VistaReporte $vista = null, ?array $diseno = null): SolicitudReporte
    {
        $definicion = $this->registro->obtener($tipo);
        $this->autorizador->verificar($usuario, $definicion->permiso());
        if (! in_array($formato, $definicion->formatos(), true)) {
            throw new ErrorReportes('formato_no_soportado', "El reporte «{$definicion->nombre()}» no se genera en {$formato->value}.");
        }
        if ($vista !== null && ($vista->tipo_reporte !== $tipo || ($vista->usuario_id !== null && $vista->usuario_id !== $usuario->id) || ! $vista->activa)) {
            throw new ErrorReportes('vista_invalida', 'La vista no corresponde a este reporte o no es accesible.');
        }

        $configuracion = $vista?->configuracion;
        if ($diseno !== null) {
            $configuracion = array_replace($configuracion ?? [], $diseno);
        }
        $parametros = array_replace($this->resolutor->filtros($configuracion), $parametros);
        unset($configuracion['filtros']);
        $validador = Validator::make($parametros, $definicion->reglas());
        if ($validador->fails()) {
            throw new ValidationException($validador);
        }
        $parametros = $validador->validated();
        $disenoResuelto = $this->resolutor->resolver($definicion, $configuracion);
        $disenoArreglo = $disenoResuelto->aArreglo();
        $huella = hash('sha256', json_encode([$tipo, self::ordenar($parametros), $disenoArreglo, $formato->value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $existente = $this->activaConHuella($usuario->id, $huella);
        if ($existente !== null) {
            return $existente;
        }

        try {
            $solicitud = DB::transaction(function () use ($usuario, $tipo, $parametros, $formato, $vista, $disenoArreglo, $huella) {
                $solicitud = SolicitudReporte::query()->create([
                    'tipo_reporte' => $tipo,
                    'vista_id' => $vista?->id,
                    'parametros' => $parametros,
                    'diseno' => $disenoArreglo,
                    'huella' => $huella,
                    'formato' => $formato,
                    'estado' => E::EnCola,
                    'solicitado_por' => $usuario->id,
                    'conexion_lectura' => $this->config->conexionLectura(),
                    'disco' => $this->config->disco(),
                ]);
                $this->historial($solicitud, null, E::EnCola, $usuario->id);
                $this->auditoria->registrar('reportes.solicitud.crear', $solicitud, null, ['tipo' => $tipo, 'formato' => $formato->value], ['parametros' => $parametros]);
                GenerarReporte::dispatch($solicitud->empresa_id, $solicitud->id);

                return $solicitud;
            });
        } catch (QueryException $e) {
            // Carrera con otra solicitud idéntica (índice único parcial de dedupe).
            $existente = $this->activaConHuella($usuario->id, $huella);
            if ($existente !== null) {
                return $existente;
            }
            throw $e;
        }

        return $solicitud;
    }

    private function activaConHuella(int $usuarioId, string $huella): ?SolicitudReporte
    {
        return SolicitudReporte::query()->where('solicitado_por', $usuarioId)->where('huella', $huella)
            ->whereIn('estado', [E::EnCola->value, E::Procesando->value])->first();
    }

    /**
     * Semáforo: pasa la solicitud a `procesando` si hay cupo en su empresa y global. Serializado con un
     * candado consultivo de transacción; los trabajos con latido vencido no ocupan cupo.
     */
    public function reclamar(int $solicitudId): bool
    {
        return DB::transaction(function () use ($solicitudId) {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('corelana.reportes.semaforo'))");
            /** @var SolicitudReporte|null $s */
            $s = SolicitudReporte::query()->whereKey($solicitudId)->lockForUpdate()->first();
            if ($s === null || $s->estado !== E::EnCola) {
                return false;
            }
            $vigente = CarbonImmutable::now()->subMinutes($this->config->minutosHuerfano());
            $ocupadas = fn () => DB::table('solicitudes_reporte')->where('estado', E::Procesando->value)->where('latido_en', '>', $vigente);
            if ($ocupadas()->where('empresa_id', $s->empresa_id)->count() >= $this->config->maximoPorEmpresa($s->empresa_id)
                || $ocupadas()->count() >= $this->config->maximoGlobal()) {
                return false;
            }
            $ahora = CarbonImmutable::now();
            $s->forceFill(['estado' => E::Procesando, 'iniciado_en' => $ahora, 'latido_en' => $ahora, 'intentos' => $s->intentos + 1, 'error' => null])->save();
            $this->historial($s, E::EnCola, E::Procesando, null);

            return true;
        });
    }

    /**
     * Despacha trabajos para las solicitudes en cola más antiguas mientras haya cupo (orden de llegada).
     * Lo invocan el trabajo al terminar y el comando corelana:reportes:despachar (respaldo programado).
     */
    public function despacharSiguientes(): int
    {
        $vigente = CarbonImmutable::now()->subMinutes($this->config->minutosHuerfano());

        return $this->contexto->ejecutarComoSistema(function () use ($vigente) {
            $ocupadas = DB::table('solicitudes_reporte')->where('estado', E::Procesando->value)->where('latido_en', '>', $vigente)
                ->selectRaw('empresa_id, COUNT(*) AS n')->groupBy('empresa_id')->pluck('n', 'empresa_id')->map(fn ($n) => (int) $n)->all();
            $libresGlobal = $this->config->maximoGlobal() - array_sum($ocupadas);
            $despachadas = 0;
            if ($libresGlobal <= 0) {
                return 0;
            }
            $pendientes = DB::table('solicitudes_reporte')->where('estado', E::EnCola->value)->orderBy('id')->limit(500)->get(['id', 'empresa_id']);
            foreach ($pendientes as $p) {
                $empresa = (int) $p->empresa_id;
                if (($ocupadas[$empresa] ?? 0) >= $this->config->maximoPorEmpresa($empresa)) {
                    continue;
                }
                GenerarReporte::dispatch($empresa, (int) $p->id);
                $ocupadas[$empresa] = ($ocupadas[$empresa] ?? 0) + 1;
                $despachadas++;
                if (--$libresGlobal <= 0) {
                    break;
                }
            }

            return $despachadas;
        });
    }

    /** Recupera trabajos huérfanos (latido vencido): vuelven a la cola (máx. 3 intentos) o fallan. */
    public function recuperarHuerfanos(): int
    {
        $limite = CarbonImmutable::now()->subMinutes($this->config->minutosHuerfano());

        return $this->contexto->ejecutarComoSistema(function () use ($limite) {
            $n = 0;
            foreach (SolicitudReporte::query()->where('estado', E::Procesando->value)->where('latido_en', '<=', $limite)->get() as $s) {
                $this->contexto->ejecutarEn($s->empresa_id, function () use ($s) {
                    DB::transaction(function () use ($s) {
                        $destino = $s->intentos >= 3 ? E::Fallido : E::EnCola;
                        $s->forceFill(['estado' => $destino, 'error' => $destino === E::Fallido ? 'El trabajo dejó de responder y agotó sus intentos.' : null])->save();
                        $this->historial($s, E::Procesando, $destino, null, 'Trabajo huérfano (latido vencido)');
                    });
                });
                $n++;
            }

            return $n;
        });
    }

    public function cancelar(SolicitudReporte $solicitud, User $usuario): SolicitudReporte
    {
        return DB::transaction(function () use ($solicitud, $usuario) {
            /** @var SolicitudReporte $s */
            $s = SolicitudReporte::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();
            if ($s->estado === E::EnCola) {
                $s->forceFill(['estado' => E::Cancelado, 'cancelado_en' => now(), 'cancelado_por' => $usuario->id, 'cancelacion_solicitada_en' => now()])->save();
                $this->historial($s, E::EnCola, E::Cancelado, $usuario->id);
            } elseif ($s->estado === E::Procesando) {
                // El trabajo revisa la marca en cada lote y se detiene (borra el archivo parcial).
                $s->forceFill(['cancelacion_solicitada_en' => now(), 'cancelado_por' => $usuario->id])->save();
            } else {
                throw ErrorReportes::estadoInvalido('el reporte', $s->estado->value, 'cancelar');
            }
            $this->auditoria->registrar('reportes.solicitud.cancelar', $s, null, ['estado' => $s->estado->value]);

            return $s;
        });
    }

    public function actualizarProgreso(SolicitudReporte $s, int $procesados): bool
    {
        DB::table('solicitudes_reporte')->where('id', $s->id)->update(['procesados' => $procesados, 'latido_en' => now(), 'updated_at' => now()]);

        return DB::table('solicitudes_reporte')->where('id', $s->id)->value('cancelacion_solicitada_en') !== null;
    }

    public function fijarTotal(SolicitudReporte $s, ?int $total): void
    {
        DB::table('solicitudes_reporte')->where('id', $s->id)->update(['total' => $total, 'latido_en' => now(), 'updated_at' => now()]);
    }

    /**
     * @param  array{ruta: string, nombre: string, tamano: int, sha256: string, procesados: int, corte_id?: int|null}  $archivo
     */
    public function completar(SolicitudReporte $solicitud, array $archivo): SolicitudReporte
    {
        return DB::transaction(function () use ($solicitud, $archivo) {
            /** @var SolicitudReporte $s */
            $s = SolicitudReporte::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();
            $ahora = CarbonImmutable::now();
            $s->forceFill([
                'estado' => E::Completado,
                'archivo_ruta' => $archivo['ruta'],
                'nombre_archivo' => $archivo['nombre'],
                'archivo_tamano' => $archivo['tamano'],
                'archivo_sha256' => $archivo['sha256'],
                'procesados' => $archivo['procesados'],
                'total' => $archivo['procesados'],
                'completado_en' => $ahora,
                'latido_en' => $ahora,
                'expira_en' => $ahora->addDays($this->config->diasExpiracion()),
            ])->save();
            $this->historial($s, E::Procesando, E::Completado, null);
            $this->auditoria->registrar('reportes.solicitud.completar', $s, null, ['filas' => $archivo['procesados'], 'sha256' => $archivo['sha256']]);
            app(Outbox::class)->registrar('reportes.reporte_completado', 'solicitud_reporte', $s->id, [
                'solicitud_uuid' => $s->uuid, 'tipo_reporte' => $s->tipo_reporte, 'formato' => $s->formato->value,
                'usuario_id' => $s->solicitado_por, 'filas' => $archivo['procesados'],
            ]);

            return $s;
        });
    }

    public function terminarCancelado(SolicitudReporte $solicitud): void
    {
        DB::transaction(function () use ($solicitud) {
            /** @var SolicitudReporte $s */
            $s = SolicitudReporte::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();
            if ($s->estado === E::Procesando) {
                $s->forceFill(['estado' => E::Cancelado, 'cancelado_en' => now()])->save();
                $this->historial($s, E::Procesando, E::Cancelado, $s->cancelado_por, 'Cancelado durante la generación');
            }
        });
    }

    public function fallar(int $solicitudId, string $mensaje): void
    {
        DB::transaction(function () use ($solicitudId, $mensaje) {
            /** @var SolicitudReporte|null $s */
            $s = SolicitudReporte::query()->whereKey($solicitudId)->lockForUpdate()->first();
            if ($s !== null && $s->estado === E::Procesando) {
                $s->forceFill(['estado' => E::Fallido, 'error' => mb_substr($mensaje, 0, 2000)])->save();
                $this->historial($s, E::Procesando, E::Fallido, null, mb_substr($mensaje, 0, 500));
            }
        });
    }

    /** Borra los archivos vencidos y marca las solicitudes como expiradas. */
    public function limpiarExpirados(?CarbonImmutable $ahora = null): int
    {
        $ahora ??= CarbonImmutable::now();

        return $this->contexto->ejecutarComoSistema(function () use ($ahora) {
            $n = 0;
            SolicitudReporte::query()->where('estado', E::Completado->value)->where('expira_en', '<=', $ahora)->orderBy('id')
                ->each(function (SolicitudReporte $s) use (&$n) {
                    $this->contexto->ejecutarEn($s->empresa_id, function () use ($s) {
                        if ($s->archivo_ruta !== null) {
                            Storage::disk($s->disco ?? $this->config->disco())->delete($s->archivo_ruta);
                        }
                        DB::transaction(function () use ($s) {
                            $s->forceFill(['estado' => E::Expirado])->save();
                            $this->historial($s, E::Completado, E::Expirado, null, 'Archivo vencido y eliminado');
                        });
                    });
                    $n++;
                });

            return $n;
        });
    }

    /**
     * Enlace temporal de descarga: URL prefirmada del almacenamiento S3-compatible o, en disco local,
     * una ruta firmada de la API (caduca en `minutos_enlace`).
     *
     * @return array{url: string, expira_en: string}
     */
    public function enlaceDescarga(SolicitudReporte $s, User $usuario): array
    {
        if ($s->estado !== E::Completado || $s->archivo_ruta === null) {
            throw ErrorReportes::estadoInvalido('el reporte', $s->estado->value, 'descargar');
        }
        $expira = CarbonImmutable::now()->addMinutes($this->config->minutosEnlace());
        $disco = $s->disco ?? $this->config->disco();
        $url = config("filesystems.disks.{$disco}.driver") === 's3'
            ? Storage::disk($disco)->temporaryUrl($s->archivo_ruta, $expira, ['ResponseContentDisposition' => 'attachment; filename="'.$s->nombre_archivo.'"'])
            : URL::temporarySignedRoute('api.v1.reportes.descargas.archivo', $expira, ['solicitud' => $s->uuid, 'usuario' => $usuario->id]);
        DB::transaction(fn () => $this->auditoria->registrar('reportes.solicitud.enlace_descarga', $s, null, null, ['expira_en' => $expira->toIso8601String()]));

        return ['url' => $url, 'expira_en' => $expira->toIso8601String()];
    }

    public function posicionEnCola(SolicitudReporte $s): ?int
    {
        if ($s->estado !== E::EnCola) {
            return null;
        }

        return DB::table('solicitudes_reporte')->where('estado', E::EnCola->value)->where('id', '<', $s->id)->count() + 1;
    }

    private function historial(SolicitudReporte $s, ?E $anterior, E $nuevo, ?int $usuarioId, ?string $motivo = null): void
    {
        DB::table('historial_estados_reporte')->insert([
            'empresa_id' => $s->empresa_id, 'solicitud_id' => $s->id, 'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $nuevo->value, 'usuario_id' => $usuarioId, 'motivo' => $motivo, 'created_at' => now(),
        ]);
    }

    /**
     * @param  array<mixed>  $datos
     * @return array<mixed>
     */
    private static function ordenar(array $datos): array
    {
        ksort($datos);
        foreach ($datos as $k => $v) {
            if (is_array($v) && ! array_is_list($v)) {
                $datos[$k] = self::ordenar($v);
            }
        }

        return $datos;
    }
}
