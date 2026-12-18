<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Dominios\Revisiones\Enums\EstadoCasoRevision;
use App\Dominios\Revisiones\Excepciones\ErrorRevision;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Casos de uso de la bandeja: asignar, tomar, resolver (delegando en el dueño) y descartar con motivo.
 *
 * Segregación: quien generó la operación (y los involucrados que declare la fuente) no puede tomar, recibir,
 * resolver ni descartar su propio caso. Además la fuente verifica el permiso del dominio dueño.
 * Candados: primero la fila del caso (FOR UPDATE), después lo que bloquee el dominio dueño.
 */
final class ServicioCasosRevision
{
    public function __construct(
        private readonly RegistroFuentesRevision $fuentes,
        private readonly IndiceCasosRevision $indice,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
    ) {}

    public function asignar(CasoRevision $caso, User $asignado, User $actor): CasoRevision
    {
        return DB::transaction(function () use ($caso, $asignado, $actor): CasoRevision {
            $caso = $this->bloquear($caso);
            $this->exigirVigente($caso);
            $this->autorizador->verificar($actor, Permisos::CASO_ASIGNAR, $caso->ambito());
            if (in_array($asignado->id, $caso->excluidosDeResolver(), true)) {
                throw ErrorRevision::segregacion();
            }
            if (! $this->autorizador->puede($asignado, Permisos::CASO_RESOLVER, $caso->ambito())) {
                throw new ErrorRevision('asignado_sin_permiso', 'La persona no puede resolver casos en el ámbito del caso.', null, 422);
            }

            return $this->ponerAsignado($caso, $asignado, $actor, 'asignado');
        });
    }

    public function tomar(CasoRevision $caso, User $actor): CasoRevision
    {
        return DB::transaction(function () use ($caso, $actor): CasoRevision {
            $caso = $this->bloquear($caso);
            $this->exigirVigente($caso);
            $this->autorizador->verificar($actor, Permisos::CASO_TOMAR, $caso->ambito());
            $this->autorizador->verificar($actor, Permisos::CASO_RESOLVER, $caso->ambito());
            $this->exigirSegregacion($caso, $actor);
            if ($caso->asignado_a !== null && $caso->asignado_a !== $actor->id) {
                throw new ErrorRevision('asignado_a_otro', 'El caso ya está asignado a otra persona.', null, 409);
            }
            if ($caso->asignado_a === $actor->id) {
                return $caso;
            }

            return $this->ponerAsignado($caso, $actor, $actor, 'tomado');
        });
    }

    /**
     * Ejecuta una acción del dueño sobre el caso. Si después de la acción el origen ya no está pendiente,
     * el caso queda resuelto; si sigue pendiente (p. ej. autorización dual a medias o el dueño lo volvió a
     * dejar en revisión), queda vigente con el evento accion_aplicada en el historial.
     *
     * @param  array<string, mixed>  $datos
     * @return array{caso: CasoRevision, resultado: ResultadoResolucion, resuelto: bool}
     */
    public function resolver(CasoRevision $caso, string $accion, array $datos, User $actor): array
    {
        return DB::transaction(function () use ($caso, $accion, $datos, $actor): array {
            $caso = $this->bloquear($caso);
            $this->exigirVigente($caso);
            $fuente = $this->fuentes->exigir($caso->tipo);
            $this->exigirSegregacion($caso, $actor);
            $this->autorizador->verificarAprobacion($actor, $caso->generado_por ?? 0, Permisos::CASO_RESOLVER, $caso->ambito());
            if ($caso->asignado_a !== null && $caso->asignado_a !== $actor->id && ! $this->autorizador->puede($actor, Permisos::CASO_ASIGNAR, $caso->ambito())) {
                throw new ErrorRevision('asignado_a_otro', 'El caso está asignado a otra persona.', null, 409);
            }

            $foto = $fuente->caso($caso->fuente_uuid);
            if ($foto === null || ! $foto->pendiente) {
                // Ya se atendió en el dominio dueño (por otra vía): se cierra sin ejecutar nada.
                $this->indice->cerrarEnOrigen($caso, null, $foto === null ? 'fuente_inexistente' : 'atendido_en_origen');

                return ['caso' => $caso, 'resultado' => new ResultadoResolucion('ya_atendido_en_origen'), 'resuelto' => true];
            }
            $definicion = $this->accion($fuente, $foto, $accion);
            $validos = validator($datos, $definicion->reglas)->validate();

            $resultado = $fuente->resolver($foto, $accion, $validos, $actor);

            $despues = $fuente->caso($caso->fuente_uuid);
            $resuelto = $despues === null || ! $despues->pendiente;
            $anterior = $caso->estado;
            if ($resuelto) {
                $this->indice->cerrarEnOrigen($caso, $actor->id, 'resuelto_desde_bandeja', $accion);
            } else {
                $caso->forceFill(['sincronizado_en' => CarbonImmutable::now()])->save();
                $this->indice->historial($caso, 'accion_aplicada', $anterior, $actor->id, ['accion' => $accion, 'estado_fuente' => $resultado->estadoFuente]);
            }
            $this->auditoria->registrar('revisiones.caso.resolver', $caso, ['estado' => $anterior->value], ['estado' => $caso->estado->value], [
                'tipo' => $caso->tipo, 'fuente_uuid' => $caso->fuente_uuid, 'accion' => $accion, 'estado_fuente' => $resultado->estadoFuente,
            ]);

            return ['caso' => $caso, 'resultado' => $resultado, 'resuelto' => $resuelto];
        });
    }

    public function descartar(CasoRevision $caso, string $motivo, User $actor): CasoRevision
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw new ErrorRevision('motivo_requerido', 'El motivo del descarte es obligatorio (mínimo 10 caracteres).');
        }

        return DB::transaction(function () use ($caso, $motivo, $actor): CasoRevision {
            $caso = $this->bloquear($caso);
            $this->exigirVigente($caso);
            $this->exigirSegregacion($caso, $actor);
            $this->autorizador->verificarAprobacion($actor, $caso->generado_por ?? 0, Permisos::CASO_DESCARTAR, $caso->ambito());

            $anterior = $caso->estado;
            $caso->forceFill([
                'estado' => EstadoCasoRevision::Descartado,
                'resuelto_por' => $actor->id,
                'resuelto_en' => CarbonImmutable::now(),
                'accion_resolucion' => 'descartado',
                'motivo_descarte' => mb_substr($motivo, 0, 1000),
            ])->save();
            $this->indice->historial($caso, 'descartado', $anterior, $actor->id, ['motivo_longitud' => mb_strlen($motivo)]);
            $this->auditoria->registrar('revisiones.caso.descartar', $caso, ['estado' => $anterior->value], ['estado' => 'descartado'], ['tipo' => $caso->tipo, 'fuente_uuid' => $caso->fuente_uuid]);

            return $caso;
        });
    }

    /**
     * Acciones vigentes del caso según su fuente (vacío si el origen ya no está pendiente).
     *
     * @return list<AccionCaso>
     */
    public function acciones(CasoRevision $caso): array
    {
        $fuente = $this->fuentes->buscar($caso->tipo);
        if ($fuente === null || ! $caso->estado->vigente()) {
            return [];
        }
        $foto = $fuente->caso($caso->fuente_uuid);

        return $foto === null || ! $foto->pendiente ? [] : $fuente->acciones($foto);
    }

    private function accion(FuenteCasosRevision $fuente, CasoFuente $foto, string $clave): AccionCaso
    {
        foreach ($fuente->acciones($foto) as $a) {
            if ($a->clave === $clave) {
                return $a;
            }
        }

        throw new ErrorRevision('accion_no_disponible', "La acción {$clave} no está disponible para este caso.", ['accion' => $clave], 422);
    }

    private function ponerAsignado(CasoRevision $caso, User $asignado, User $actor, string $evento): CasoRevision
    {
        $anterior = $caso->estado;
        $previo = $caso->asignado_a;
        $caso->forceFill(['estado' => EstadoCasoRevision::Asignado, 'asignado_a' => $asignado->id, 'asignado_en' => CarbonImmutable::now()])->save();
        $this->indice->historial($caso, $evento, $anterior, $actor->id, ['asignado_uuid' => $asignado->uuid, 'previo_id' => $previo]);
        $this->auditoria->registrar('revisiones.caso.'.($evento === 'tomado' ? 'tomar' : 'asignar'), $caso, ['asignado_a' => $previo], ['asignado_a' => $asignado->id]);

        return $caso;
    }

    private function bloquear(CasoRevision $caso): CasoRevision
    {
        /** @var CasoRevision|null $bloqueado */
        $bloqueado = CasoRevision::query()->whereKey($caso->id)->lockForUpdate()->first();

        return $bloqueado ?? throw ErrorRevision::noEncontrado();
    }

    private function exigirVigente(CasoRevision $caso): void
    {
        if (! $caso->estado->vigente()) {
            throw new ErrorRevision('caso_cerrado', 'El caso ya está '.$caso->estado->value.'.', ['estado' => $caso->estado->value], 409);
        }
    }

    private function exigirSegregacion(CasoRevision $caso, User $actor): void
    {
        if (in_array($actor->id, $caso->excluidosDeResolver(), true)) {
            throw ErrorRevision::segregacion();
        }
    }
}
