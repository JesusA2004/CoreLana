<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Desembolsos\Contratos\ProveedorDispersion;
use App\Dominios\Desembolsos\Datos\ContextoEjecucion;
use App\Dominios\Desembolsos\Datos\OrdenDispersion;
use App\Dominios\Desembolsos\Datos\RespuestaDispersion;
use App\Dominios\Desembolsos\Datos\ResultadoEjecucion;
use App\Dominios\Desembolsos\Enums\EstadoIntentoDesembolso;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\IntentoDesembolso;
use App\Dominios\Desembolsos\Modelos\LoteDispersion;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Dispersión bancaria (SPEI por API, layout de banca electrónica y confirmaciones).
 *
 * SPEI por API — tres pasos para no retener bloqueos durante la llamada al banco (ADR 0006 §3):
 *   1. preparar (Idempotencia + transacción): solicitud → en_proceso e intento `enviado` (referencia folio-n).
 *   2. llamar al ProveedorDispersion FUERA de la transacción (si el intento ya estaba enviado, primero se
 *      consulta su estado: el banco deduplica por referencia).
 *   3. procesarRespuesta (transacción): exitoso → núcleo de ejecución (crédito activado, póliza...);
 *      rechazado → solicitud fallida (se reintenta con reintentar() + nuevo envío); pendiente → el intento
 *      queda pendiente_confirmacion hasta consulta o importación de confirmación.
 */
final class ServicioDispersion
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly Idempotencia $idempotencia,
        private readonly BitacoraSolicitud $bitacora,
        private readonly ServicioSolicitudesDesembolso $solicitudes,
        private readonly ServicioDesembolsos $desembolsos,
        private readonly ProveedorDispersion $proveedor,
        private readonly LayoutBancario $layout,
        private readonly FechaNegocio $fechas,
    ) {}

    // ------------------------------------------------------------------ SPEI por API

    public function ejecutarSpei(SolicitudDesembolso $solicitud, User $operador, string $claveIdempotencia): ResultadoEjecucion
    {
        $this->autorizador->verificar($operador, Permisos::EJECUTAR_SPEI, $solicitud->ambito(), $solicitud->neto_a_entregar);
        if ($solicitud->metodo !== MetodoDesembolso::TransferenciaSpei) {
            throw new ErrorDesembolso('metodo_distinto', 'La solicitud no es por transferencia SPEI.', ['metodo' => $solicitud->metodo->value]);
        }
        $this->solicitudes->exigirSinBloqueos($solicitud, 'ejecucion', $operador);

        $r = $this->idempotencia->ejecutar('desembolsos.ejecutar_spei', $claveIdempotencia, ['solicitud' => $solicitud->uuid], function () use ($solicitud, $operador): ResultadoOperacion {
            $s = $this->solicitudes->bloquear($solicitud);
            if ($s->estado === EstadoSolicitudDesembolso::Ejecutada) {
                return new ResultadoOperacion(['intento_uuid' => null], 'solicitud_desembolso', $s->id);
            }
            $intento = $this->prepararIntento($s, $operador, 'spei', $this->proveedor->clave(), EstadoIntentoDesembolso::Enviado);

            return new ResultadoOperacion(['intento_uuid' => $intento->uuid], 'intento_desembolso', $intento->id);
        }, $operador->id);

        $intentoUuid = $r->respuesta['intento_uuid'] ?? null;
        if (is_string($intentoUuid)) {
            /** @var IntentoDesembolso $intento */
            $intento = IntentoDesembolso::query()->where('uuid', $intentoUuid)->firstOrFail();
            if ($intento->estado->vivo()) {
                // Envío nuevo: se dispersa. Repetición (reintento tras caída): primero se consulta al banco
                // por la referencia para no duplicar la transferencia.
                $respuesta = match (true) {
                    $intento->estado !== EstadoIntentoDesembolso::Enviado => $this->proveedor->consultar($intento->referencia_envio),
                    $r->repetida => $this->proveedor->consultar($intento->referencia_envio) ?? $this->proveedor->dispersar($this->orden($solicitud->refresh(), $intento)),
                    default => $this->proveedor->dispersar($this->orden($solicitud->refresh(), $intento)),
                };
                if ($respuesta !== null) {
                    $this->procesarRespuesta($intento, $respuesta, $operador);
                }
            }
        }

        $resultado = $this->desembolsos->resultadoDe($solicitud->refresh());
        $ultimo = IntentoDesembolso::query()->where('solicitud_desembolso_id', $solicitud->id)->orderByDesc('numero')->first();

        return new ResultadoEjecucion($resultado->solicitudUuid, $resultado->estado, $resultado->desembolsoUuid, $resultado->folio, $resultado->montoNeto, $resultado->creditoUuid, $resultado->estadoCredito, $ultimo?->uuid, $resultado->claveRastreo ?? $ultimo?->clave_rastreo, $resultado->observaciones);
    }

    /** Consulta al proveedor un intento pendiente y aplica su respuesta (job o pantalla de monitoreo). */
    public function consultarIntento(IntentoDesembolso $intento, User $operador): IntentoDesembolso
    {
        $this->autorizador->verificar($operador, Permisos::CONFIRMAR_DISPERSION, $this->ambitoIntento($intento));
        if ($intento->estado->vivo() && $intento->canal === 'spei') {
            $respuesta = $this->proveedor->consultar($intento->referencia_envio);
            if ($respuesta !== null) {
                $this->procesarRespuesta($intento, $respuesta, $operador);
            }
        }

        return $intento->refresh();
    }

    /**
     * Registra la respuesta bancaria de un intento vivo (idempotente: un intento resuelto no cambia).
     * Exitoso ⇒ ejecuta el núcleo; si el núcleo no puede aplicarse (p. ej. liquidación desactualizada) el
     * dinero YA salió: la solicitud queda en_proceso con observación `dispersado_sin_aplicar` y alerta.
     */
    public function procesarRespuesta(IntentoDesembolso $intento, RespuestaDispersion $respuesta, User $operador): void
    {
        DB::transaction(function () use ($intento, $respuesta, $operador): void {
            $s = $this->solicitudes->bloquear(SolicitudDesembolso::query()->findOrFail($intento->solicitud_desembolso_id));
            /** @var IntentoDesembolso $i */
            $i = IntentoDesembolso::query()->whereKey($intento->id)->lockForUpdate()->firstOrFail();
            if (! $i->estado->vivo()) {
                return;
            }
            if ($respuesta->estado === RespuestaDispersion::PENDIENTE) {
                if ($i->estado === EstadoIntentoDesembolso::Enviado) {
                    $i->forceFill(['estado' => EstadoIntentoDesembolso::PendienteConfirmacion, 'respuesta_resumen' => $respuesta->resumen])->save();
                }

                return;
            }
            if ($respuesta->estado === RespuestaDispersion::RECHAZADO) {
                $i->forceFill([
                    'estado' => EstadoIntentoDesembolso::Rechazado, 'motivo_rechazo' => $respuesta->motivo,
                    'respuesta_resumen' => $respuesta->resumen, 'resuelto_en' => Carbon::now(),
                ])->save();
                $this->auditoria->registrar('desembolsos.intento.rechazado', $i, null, ['motivo' => $respuesta->motivo]);
                if ($s->estado === EstadoSolicitudDesembolso::EnProceso) {
                    $this->bitacora->transicion($s, EstadoSolicitudDesembolso::Fallida, $operador->id, 'Dispersión rechazada: '.$respuesta->motivo, ['intento_uuid' => $i->uuid, 'motivo' => $respuesta->motivo]);
                }

                return;
            }
            $i->forceFill([
                'estado' => EstadoIntentoDesembolso::Exitoso, 'clave_rastreo' => $respuesta->claveRastreo,
                'respuesta_resumen' => $respuesta->resumen, 'resuelto_en' => Carbon::now(),
            ])->save();
            $this->auditoria->registrar('desembolsos.intento.exitoso', $i, null, ['clave_rastreo' => $respuesta->claveRastreo]);
            $this->aplicarIntentoExitoso($s, $i, $operador, $respuesta->fechaLiquidacion);
        });
    }

    /**
     * Reaplica el núcleo de un intento exitoso cuyo desembolso no se pudo registrar (tras recotizar...).
     */
    public function reaplicar(SolicitudDesembolso $solicitud, User $operador): ResultadoEjecucion
    {
        $this->autorizador->verificar($operador, Permisos::CONFIRMAR_DISPERSION, $solicitud->ambito());
        DB::transaction(function () use ($solicitud, $operador): void {
            $s = $this->solicitudes->bloquear($solicitud);
            /** @var IntentoDesembolso|null $i */
            $i = IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('estado', EstadoIntentoDesembolso::Exitoso->value)->orderByDesc('numero')->first();
            if ($i === null || Desembolso::query()->where('solicitud_desembolso_id', $s->id)->exists()) {
                throw new ErrorDesembolso('nada_que_reaplicar', 'No hay una dispersión exitosa pendiente de aplicar.', null, 409);
            }
            $this->aplicarIntentoExitoso($s, $i, $operador, null);
        });

        return $this->desembolsos->resultadoDe($solicitud->refresh());
    }

    private function aplicarIntentoExitoso(SolicitudDesembolso $s, IntentoDesembolso $i, User $operador, ?CarbonImmutable $fechaLiquidacion): void
    {
        if ($s->estado !== EstadoSolicitudDesembolso::EnProceso) {
            // Solo puede pasar con una confirmación tardía de un intento ya rechazado/cancelado: alerta.
            $this->outbox->registrar('desembolsos.dispersion_sin_solicitud_activa', 'solicitud_desembolso', $s->id, ['solicitud_desembolso_uuid' => $s->uuid, 'intento_uuid' => $i->uuid, 'estado' => $s->estado->value]);

            return;
        }
        try {
            DB::transaction(fn () => $this->desembolsos->aplicar($s, fn (SolicitudDesembolso $s) => new ContextoEjecucion(
                operador: $operador,
                canal: $i->canal,
                fechaValor: $fechaLiquidacion !== null ? $fechaLiquidacion->startOfDay() : $this->fechas->hoy(),
                dispersadoEn: CarbonImmutable::now(),
                medio: $this->desembolsos->medioBancario($s),
                cuentaBancariaId: $s->cuenta_bancaria_id,
                intentoId: $i->id,
                referenciaBancaria: $i->referencia_envio,
                claveRastreo: $i->clave_rastreo,
            )));
        } catch (ExcepcionApi $e) {
            $this->bitacora->evento($s, 'observacion', 'dispersado_sin_aplicar', 'El banco confirmó la dispersión pero no se pudo aplicar: '.$e->codigo.' '.$e->getMessage(), $operador->id, ['intento_uuid' => $i->uuid]);
            $this->outbox->registrar('desembolsos.dispersado_sin_aplicar', 'solicitud_desembolso', $s->id, ['solicitud_desembolso_uuid' => $s->uuid, 'intento_uuid' => $i->uuid, 'codigo' => $e->codigo, 'sucursal_id' => $s->sucursal_id]);
        }
    }

    /** fallida → reintentada: habilita un nuevo envío (nuevo intento con número consecutivo). */
    public function reintentar(SolicitudDesembolso $solicitud, User $operador, ?string $motivo = null): SolicitudDesembolso
    {
        return DB::transaction(function () use ($solicitud, $operador, $motivo): SolicitudDesembolso {
            $s = $this->solicitudes->bloquear($solicitud);
            $this->autorizador->verificar($operador, Permisos::REINTENTAR, $s->ambito());
            if ($s->estado !== EstadoSolicitudDesembolso::Fallida) {
                throw ErrorDesembolso::estadoInvalido($s->estado->value, 'reintentar');
            }
            $this->bitacora->transicion($s, EstadoSolicitudDesembolso::Reintentada, $operador->id, $motivo ?? 'Reintento de dispersión');

            return $s;
        });
    }

    /**
     * Confirmación manual de un intento (operador de tesorería con el comprobante del banco).
     */
    public function confirmarManual(IntentoDesembolso $intento, User $operador, bool $exitoso, ?string $claveRastreo, ?string $motivo, ?string $fecha = null): IntentoDesembolso
    {
        $this->autorizador->verificar($operador, Permisos::CONFIRMAR_DISPERSION, $this->ambitoIntento($intento));
        if ($exitoso && ($claveRastreo === null || trim($claveRastreo) === '')) {
            throw new ErrorDesembolso('clave_rastreo_requerida', 'Una confirmación exitosa requiere la clave de rastreo.');
        }
        $this->procesarRespuesta($intento, new RespuestaDispersion(
            $exitoso ? RespuestaDispersion::EXITOSO : RespuestaDispersion::RECHAZADO,
            $exitoso ? trim((string) $claveRastreo) : null,
            $exitoso ? null : ($motivo ?? 'rechazo_manual'),
            $fecha !== null ? FechaNegocio::de($fecha) : null,
            ['origen' => 'manual', 'usuario_id' => $operador->id],
        ), $operador);

        return $intento->refresh();
    }

    // ------------------------------------------------------------------ layout

    /**
     * Genera el layout para carga manual de las solicitudes SPEI autorizadas de una cuenta bancaria.
     * Cada solicitud incluida pasa a en_proceso con un intento `pendiente_confirmacion` (canal layout).
     * Las que tienen persona bloqueada se excluyen y el rechazo queda registrado.
     *
     * @param  list<string>  $solicitudesUuid
     * @return array{lote_uuid: string|null, folio: string|null, operaciones: int, total: string, excluidas: list<array{solicitud_desembolso_uuid: string, motivo: string}>}
     */
    public function exportarLayout(string $cuentaBancariaUuid, array $solicitudesUuid, User $operador, string $claveIdempotencia, string $formato = 'csv'): array
    {
        $this->autorizador->verificar($operador, Permisos::LAYOUT_EXPORTAR);
        if (! in_array($formato, LayoutBancario::FORMATOS, true)) {
            throw new ErrorDesembolso('formato_invalido', 'Formato de layout no soportado (csv | txt).');
        }
        sort($solicitudesUuid);

        $r = $this->idempotencia->ejecutar('desembolsos.exportar_layout', $claveIdempotencia, ['cuenta' => $cuentaBancariaUuid, 'solicitudes' => $solicitudesUuid, 'formato' => $formato], function () use ($cuentaBancariaUuid, $solicitudesUuid, $operador, $formato): ResultadoOperacion {
            /** @var CuentaBancaria|null $cuenta */
            $cuenta = CuentaBancaria::query()->where('uuid', $cuentaBancariaUuid)->first();
            if ($cuenta === null) {
                throw new ErrorDesembolso('cuenta_bancaria_invalida', 'La cuenta bancaria no existe en la empresa.', null, 404);
            }
            $solicitudes = SolicitudDesembolso::query()->whereIn('uuid', $solicitudesUuid)->orderBy('id')->lockForUpdate()->get();
            $excluidas = [];
            $incluidas = [];
            foreach ($solicitudes as $s) {
                $motivo = match (true) {
                    $s->metodo !== MetodoDesembolso::TransferenciaSpei => 'metodo_distinto',
                    ! in_array($s->estado, [EstadoSolicitudDesembolso::Autorizada, EstadoSolicitudDesembolso::Reintentada], true) => 'estado_'.$s->estado->value,
                    $s->cuenta_bancaria_id !== $cuenta->id => 'cuenta_distinta',
                    ! $this->autorizador->puede($operador, Permisos::EJECUTAR_SPEI, $s->ambito(), $s->neto_a_entregar) => 'sin_permiso',
                    default => null,
                };
                if ($motivo === null && ($bloqueos = $this->solicitudes->bloqueosVigentes($s)) !== []) {
                    $this->solicitudes->registrarRechazoBloqueo($s, 'layout', $operador, $bloqueos);
                    $motivo = 'persona_bloqueada';
                }
                if ($motivo !== null) {
                    $excluidas[] = ['solicitud_desembolso_uuid' => $s->uuid, 'motivo' => $motivo];

                    continue;
                }
                $incluidas[] = $s;
            }
            foreach (array_diff($solicitudesUuid, $solicitudes->pluck('uuid')->all()) as $faltante) {
                $excluidas[] = ['solicitud_desembolso_uuid' => (string) $faltante, 'motivo' => 'inexistente'];
            }
            if ($incluidas === []) {
                return new ResultadoOperacion(['lote_uuid' => null, 'folio' => null, 'operaciones' => 0, 'total' => '0.00', 'excluidas' => $excluidas]);
            }

            $folio = $this->folios->siguiente('lote_dispersion', '', 'LD', 8);
            $total = Decimal::cero();
            $filas = [];
            $intentos = [];
            foreach ($incluidas as $s) {
                $intento = $this->prepararIntento($s, $operador, 'layout', 'layout_'.$formato, EstadoIntentoDesembolso::PendienteConfirmacion);
                $intentos[] = $intento;
                $orden = $this->orden($s, $intento);
                $total = $total->plus($s->neto_a_entregar);
                $filas[] = [
                    'referencia' => $intento->referencia_envio,
                    'clabe_beneficiario' => $orden->clabeBeneficiario,
                    'nombre_beneficiario' => $orden->nombreBeneficiario,
                    'monto' => (string) $s->neto_a_entregar,
                    'concepto' => $orden->concepto,
                    'referencia_numerica' => $orden->referenciaNumerica,
                ];
            }
            $contenido = $this->layout->generar($filas, $formato);
            $disco = (string) config('documentos.disco', 'local');
            $ruta = AlmacenDocumentos::ruta('desembolsos', 'layouts', $folio.'.'.$formato);
            Storage::disk($disco)->put($ruta, $contenido);
            DB::afterRollBack(fn () => Storage::disk($disco)->delete($ruta));
            /** @var LoteDispersion $lote */
            $lote = LoteDispersion::query()->create([
                'folio' => $folio, 'cuenta_bancaria_id' => $cuenta->id, 'formato' => $formato, 'operaciones' => count($incluidas),
                'total' => Decimal::texto($total), 'disco' => $disco, 'ruta' => $ruta, 'hash_sha256' => hash('sha256', $contenido), 'generado_por' => $operador->id,
            ]);
            IntentoDesembolso::query()->whereIn('id', array_map(fn (IntentoDesembolso $i) => $i->id, $intentos))->update(['lote_dispersion_id' => $lote->id]);
            $this->auditoria->registrar('desembolsos.layout.exportar', $lote, null, ['folio' => $folio, 'operaciones' => count($incluidas), 'total' => Decimal::texto($total)], ['excluidas' => count($excluidas)]);

            return new ResultadoOperacion([
                'lote_uuid' => $lote->uuid, 'folio' => $folio, 'operaciones' => count($incluidas), 'total' => Decimal::texto($total), 'excluidas' => $excluidas,
            ], 'lote_dispersion', $lote->id);
        }, $operador->id);

        /** @var array{lote_uuid: string|null, folio: string|null, operaciones: int, total: string, excluidas: list<array{solicitud_desembolso_uuid: string, motivo: string}>} $respuesta */
        $respuesta = $r->respuesta;

        return $respuesta;
    }

    /**
     * Importa el archivo de confirmación del banco (por referencia de envío). Cada línea se procesa en su
     * propio savepoint: una línea inválida no impide aplicar las demás.
     *
     * @return array{procesadas: int, exitosas: int, rechazadas: int, errores: list<array{linea: int, referencia: string, error: string}>}
     */
    public function importarConfirmacion(string $contenido, User $operador, string $claveIdempotencia): array
    {
        $this->autorizador->verificar($operador, Permisos::CONFIRMACION_IMPORTAR);
        $lineas = $this->layout->leerConfirmacion($contenido);

        $r = $this->idempotencia->ejecutar('desembolsos.importar_confirmacion', $claveIdempotencia, ['sha256' => hash('sha256', $contenido)], function () use ($lineas, $operador): ResultadoOperacion {
            $resumen = ['procesadas' => 0, 'exitosas' => 0, 'rechazadas' => 0, 'errores' => []];
            foreach ($lineas as $l) {
                /** @var IntentoDesembolso|null $intento */
                $intento = IntentoDesembolso::query()->where('referencia_envio', $l['referencia'])->first();
                if ($intento === null) {
                    $resumen['errores'][] = ['linea' => $l['linea'], 'referencia' => $l['referencia'], 'error' => 'referencia_inexistente'];

                    continue;
                }
                if (! $intento->estado->vivo()) {
                    $resumen['errores'][] = ['linea' => $l['linea'], 'referencia' => $l['referencia'], 'error' => 'intento_ya_resuelto'];

                    continue;
                }
                // El permiso de importar es de empresa; cada línea exige además confirmar en el ámbito de su solicitud.
                if (! $this->autorizador->puede($operador, Permisos::CONFIRMAR_DISPERSION, $this->ambitoIntento($intento))) {
                    $resumen['errores'][] = ['linea' => $l['linea'], 'referencia' => $l['referencia'], 'error' => 'sin_permiso'];

                    continue;
                }
                try {
                    $this->procesarRespuesta($intento, new RespuestaDispersion(
                        $l['estado'] === 'exitoso' ? RespuestaDispersion::EXITOSO : RespuestaDispersion::RECHAZADO,
                        $l['estado'] === 'exitoso' ? $l['clave_rastreo'] : null,
                        $l['estado'] === 'exitoso' ? null : ($l['motivo'] ?? 'rechazo_banco'),
                        $l['fecha'] !== null ? FechaNegocio::de($l['fecha']) : null,
                        ['origen' => 'importacion', 'linea' => $l['linea']],
                    ), $operador);
                } catch (\InvalidArgumentException|ExcepcionApi $e) {
                    $resumen['errores'][] = ['linea' => $l['linea'], 'referencia' => $l['referencia'], 'error' => mb_substr($e->getMessage(), 0, 200)];

                    continue;
                }
                $resumen['procesadas']++;
                $resumen[$l['estado'] === 'exitoso' ? 'exitosas' : 'rechazadas']++;
            }
            $this->auditoria->registrar('desembolsos.confirmacion.importar', null, null, array_diff_key($resumen, ['errores' => true]) + ['errores' => count($resumen['errores'])]);

            return new ResultadoOperacion($resumen);
        }, $operador->id);

        /** @var array{procesadas: int, exitosas: int, rechazadas: int, errores: list<array{linea: int, referencia: string, error: string}>} $respuesta */
        $respuesta = $r->respuesta;

        return $respuesta;
    }

    // ------------------------------------------------------------------ apoyo

    private function prepararIntento(SolicitudDesembolso $s, User $operador, string $canal, string $proveedor, EstadoIntentoDesembolso $estado): IntentoDesembolso
    {
        if (! $s->estado->ejecutable()) {
            throw ErrorDesembolso::estadoInvalido($s->estado->value, 'dispersar');
        }
        /** @var IntentoDesembolso|null $vivo */
        $vivo = IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)
            ->whereIn('estado', [EstadoIntentoDesembolso::Enviado->value, EstadoIntentoDesembolso::PendienteConfirmacion->value])->first();
        if ($vivo !== null) {
            if ($canal === 'spei' && $vivo->canal === 'spei') {
                return $vivo;
            }
            throw new ErrorDesembolso('envio_en_curso', 'La solicitud ya tiene una dispersión enviada sin confirmar.', ['intento_uuid' => $vivo->uuid], 409);
        }
        if (Desembolso::query()->where('solicitud_desembolso_id', $s->id)->exists()
            || IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('estado', EstadoIntentoDesembolso::Exitoso->value)->exists()) {
            throw new ErrorDesembolso('ya_dispersada', 'La solicitud ya tiene una dispersión exitosa.', null, 409);
        }
        $this->solicitudes->validarListaParaAutorizar($s);
        if ($s->estado !== EstadoSolicitudDesembolso::EnProceso) {
            $this->bitacora->transicion($s, EstadoSolicitudDesembolso::EnProceso, $operador->id, 'Dispersión '.$canal);
        }
        $numero = (int) IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->max('numero') + 1;
        $referencia = $s->folio.'-'.$numero;
        $orden = $this->orden($s, null, $referencia, $numero);

        /** @var IntentoDesembolso $intento */
        $intento = IntentoDesembolso::query()->create([
            'solicitud_desembolso_id' => $s->id,
            'numero' => $numero,
            'canal' => $canal,
            'proveedor' => $proveedor,
            'referencia_envio' => $referencia,
            'monto' => $s->neto_a_entregar,
            'estado' => $estado,
            'solicitud_resumen' => $orden->resumen(),
            'enviado_por' => $operador->id,
            'enviado_en' => Carbon::now(),
        ]);
        $this->auditoria->registrar('desembolsos.intento.enviar', $intento, null, ['canal' => $canal, 'numero' => $numero, 'monto' => (string) $intento->monto]);

        return $intento;
    }

    private function orden(SolicitudDesembolso $s, ?IntentoDesembolso $intento, ?string $referencia = null, ?int $numero = null): OrdenDispersion
    {
        $clabe = (string) $s->beneficiario_clabe_cifrada;
        $cuentaOrdenante = $s->cuenta_bancaria_id !== null ? CuentaBancaria::query()->whereKey($s->cuenta_bancaria_id)->value('alias') : null;
        $numeroContrato = (string) DB::table('creditos')->where('id', $s->credito_id)->value('numero_contrato');

        return new OrdenDispersion(
            referenciaEnvio: $intento !== null ? $intento->referencia_envio : (string) $referencia,
            numeroIntento: $intento !== null ? $intento->numero : (int) $numero,
            monto: $s->neto_a_entregar,
            clabeBeneficiario: $clabe,
            nombreBeneficiario: LayoutBancario::limpiar($s->beneficiario_nombre, 40),
            concepto: LayoutBancario::limpiar('DESEMBOLSO '.$numeroContrato, 40),
            referenciaNumerica: str_pad((string) ($s->id % 10_000_000), 7, '0', STR_PAD_LEFT),
            cuentaOrdenante: is_string($cuentaOrdenante) ? $cuentaOrdenante : null,
            fecha: $this->fechas->hoy(),
            moneda: $s->moneda,
        );
    }

    /** Ámbito (sucursal) de la solicitud de desembolso del intento. */
    private function ambitoIntento(IntentoDesembolso $intento): AmbitoOperacion
    {
        return SolicitudDesembolso::query()->findOrFail($intento->solicitud_desembolso_id)->ambito();
    }
}
