<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Desembolsos\Datos\DatosDesembolsoCampo;
use App\Dominios\Desembolsos\Datos\ResultadoDesembolsoCampo;
use App\Dominios\Desembolsos\Enums\EstadoRecepcionCampo;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\RecepcionDesembolsoCampo;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Entrega de desembolso en campo por el gestor (ADR 0006: lo entregado en campo YA ocurrió).
 *
 *  1. Se PERSISTE primero la recepción (idempotente por uuid de operación offline).
 *  2. Se valida (solicitud, método efectivo, estado, monto = neto, bloqueos, permisos) y se ejecuta el núcleo
 *     en un savepoint con canal `campo` desde la sesión de caja del gestor (continuidad si no hay sesión).
 *  3. Si algo no cuadra NO se pierde la entrega: queda EN REVISIÓN con observación (y alerta vía outbox
 *     `desembolsos.entrega_campo_en_revision`) para resolución humana.
 *
 * Es el punto de entrada del manejador offline `desembolso_efectivo` de Sincronización.
 */
final class ServicioDesembolsoCampo
{
    public function __construct(
        private readonly ServicioDesembolsos $desembolsos,
        private readonly ServicioSolicitudesDesembolso $solicitudes,
        private readonly BitacoraSolicitud $bitacora,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function registrarDesembolsoCampo(DatosDesembolsoCampo $d): ResultadoDesembolsoCampo
    {
        return DB::transaction(function () use ($d): ResultadoDesembolsoCampo {
            $empresaId = $this->contexto->idRequerido();
            $solicitudId = SolicitudDesembolso::query()->where('uuid', $d->solicitudUuid)->value('id');
            DB::statement(
                'INSERT INTO recepciones_desembolso_campo (uuid, empresa_id, uuid_operacion, solicitud_desembolso_uuid, solicitud_desembolso_id, gestor_usuario_id, fecha_entrega, monto_entregado, ruta_id, cobertura_id, metadatos, estado, observaciones, intentos, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?::jsonb, 0, now(), now())
                 ON CONFLICT (empresa_id, uuid_operacion) DO NOTHING',
                [(string) Str::uuid7(), $empresaId, $d->uuidOperacion, $d->solicitudUuid, $solicitudId, $d->gestor->id, $d->fechaEntrega, (string) $d->monto, $d->rutaId, $d->coberturaId, json_encode($d->metadatos, JSON_THROW_ON_ERROR), EstadoRecepcionCampo::Recibida->value, '[]']
            );
            /** @var RecepcionDesembolsoCampo $r */
            $r = RecepcionDesembolsoCampo::query()->where('uuid_operacion', $d->uuidOperacion)->lockForUpdate()->firstOrFail();
            if ($r->estado !== EstadoRecepcionCampo::Recibida) {
                return $this->resultado($r, true);
            }
            $r->forceFill(['intentos' => $r->intentos + 1])->save();

            /** @var SolicitudDesembolso|null $s */
            $s = $r->solicitud_desembolso_id !== null ? SolicitudDesembolso::query()->whereKey($r->solicitud_desembolso_id)->lockForUpdate()->first() : null;
            $problema = $this->validar($r, $s, $d);
            if ($problema !== null) {
                return $this->enRevision($r, $s, $problema[0], $problema[1]);
            }
            /** @var SolicitudDesembolso $s */
            $bloqueos = $this->solicitudes->bloqueosVigentes($s);
            if ($bloqueos !== []) {
                $this->solicitudes->registrarRechazoBloqueo($s, 'entrega_campo', $d->gestor, $bloqueos);

                return $this->enRevision($r, $s, 'persona_bloqueada', 'La persona tiene un bloqueo vigente: la entrega queda en revisión.');
            }

            try {
                $desembolso = DB::transaction(function () use ($s, $d, $r): Desembolso {
                    if ($s->estado !== EstadoSolicitudDesembolso::EnProceso) {
                        $this->bitacora->transicion($s, EstadoSolicitudDesembolso::EnProceso, $d->gestor->id, 'Entrega en campo');
                    }

                    return $this->desembolsos->aplicar($s, $this->desembolsos->medioEfectivo($s, $d->gestor, $d->cajaUuid, FechaNegocio::de($d->fechaEntrega), 'campo', $d->rutaId, $d->coberturaId, $r->uuid_operacion));
                });
            } catch (ExcepcionApi|AuthorizationException $e) {
                $s->refresh();
                $codigo = $e instanceof ExcepcionApi ? $e->codigo : 'autorizacion_denegada';

                return $this->enRevision($r, $s, 'no_aplicable', mb_substr($codigo.': '.$e->getMessage(), 0, 280));
            }

            $observaciones = [];
            foreach ((array) ($desembolso->metadatos['observaciones'] ?? []) as $o) {
                $observaciones[] = ['codigo' => (string) $o['codigo'], 'mensaje' => (string) $o['mensaje']];
            }
            if (($desembolso->metadatos['sesion_continuidad'] ?? false) === true) {
                $observaciones[] = ['codigo' => 'sesion_continuidad', 'mensaje' => 'Entregado desde sesión de continuidad de caja.'];
            }
            $r->forceFill([
                'estado' => $observaciones === [] ? EstadoRecepcionCampo::Aplicada : EstadoRecepcionCampo::AplicadaConObservacion,
                'observaciones' => $observaciones,
                'desembolso_id' => $desembolso->id,
            ])->save();

            return $this->resultado($r, false);
        });
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function validar(RecepcionDesembolsoCampo $r, ?SolicitudDesembolso $s, DatosDesembolsoCampo $d): ?array
    {
        if ($s === null) {
            return ['solicitud_inexistente', 'La solicitud de desembolso no existe en la empresa.'];
        }
        if ($s->metodo !== MetodoDesembolso::EfectivoCaja) {
            return ['metodo_distinto', 'La solicitud no es de entrega en efectivo.'];
        }
        if ($s->estado === EstadoSolicitudDesembolso::Ejecutada) {
            return ['ya_ejecutada', 'La solicitud ya se ejecutó por otro canal: posible entrega duplicada.'];
        }
        if (! $s->estado->ejecutable()) {
            return ['estado_no_ejecutable', 'La solicitud está en estado '.$s->estado->value.'.'];
        }
        if (! $r->monto_entregado->isEqualTo($s->neto_a_entregar)) {
            return ['monto_distinto', 'El monto entregado ('.$r->monto_entregado.') no coincide con el neto autorizado ('.$s->neto_a_entregar.').'];
        }
        if (! $this->autorizador->puede($d->gestor, Permisos::EJECUTAR_CAMPO, $s->ambito(), $s->neto_a_entregar)) {
            return ['sin_permiso', 'El gestor no tiene permiso para entregar este desembolso.'];
        }

        return null;
    }

    private function enRevision(RecepcionDesembolsoCampo $r, ?SolicitudDesembolso $s, string $codigo, string $mensaje): ResultadoDesembolsoCampo
    {
        $r->forceFill(['estado' => EstadoRecepcionCampo::EnRevision, 'observaciones' => [['codigo' => $codigo, 'mensaje' => $mensaje]]])->save();
        if ($s !== null && ! $s->estado->esFinal()) {
            $this->bitacora->evento($s, 'observacion', 'entrega_campo_'.$codigo, $mensaje, $r->gestor_usuario_id, ['recepcion_uuid' => $r->uuid]);
        }
        $this->auditoria->registrar('desembolsos.campo.en_revision', $r, null, ['codigo' => $codigo]);
        $this->outbox->registrar('desembolsos.entrega_campo_en_revision', 'recepcion_desembolso_campo', $r->id, [
            'recepcion_uuid' => $r->uuid, 'uuid_operacion' => $r->uuid_operacion, 'solicitud_desembolso_uuid' => $r->solicitud_desembolso_uuid,
            'gestor_usuario_id' => $r->gestor_usuario_id, 'monto' => (string) $r->monto_entregado, 'codigo' => $codigo,
            'sucursal_id' => $s?->sucursal_id, 'registrado_en' => CarbonImmutable::now()->toIso8601String(),
        ]);

        return $this->resultado($r, false);
    }

    private function resultado(RecepcionDesembolsoCampo $r, bool $repetida): ResultadoDesembolsoCampo
    {
        $desembolso = $r->desembolso_id !== null ? Desembolso::query()->find($r->desembolso_id) : null;
        $credito = $desembolso !== null ? Credito::query()->whereKey($desembolso->credito_id)->value('uuid') : null;
        $observaciones = array_map(fn (array $o) => ['codigo' => (string) $o['codigo'], 'mensaje' => (string) $o['mensaje']], $r->observaciones);

        return new ResultadoDesembolsoCampo($r->uuid, $r->estado->value, $observaciones, $desembolso?->uuid, is_string($credito) ? $credito : null, $repetida);
    }
}
