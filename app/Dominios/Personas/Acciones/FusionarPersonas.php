<?php

namespace App\Dominios\Personas\Acciones;

use App\Dominios\Personas\Enums\EstadoPersona;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\SolicitudFusion;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fusión controlada de personas duplicadas (autorización dual).
 *
 *  1. solicitar(): quien tiene personas.persona.fusionar registra la solicitud.
 *  2. aplicar(): OTRO usuario con personas.persona.autorizar_fusion la aplica
 *     (Autorizador::verificarAprobacion valida segregación: nadie aprueba lo propio).
 *
 * Al aplicar se re-apuntan roles e información a la persona destino. La persona
 * absorbida NUNCA se borra: queda estado=fusionada, fusionada_en, persona_destino_id.
 * Sus datos de identidad (CURP/RFC cifrados) permanecen en ella como historia.
 */
final class FusionarPersonas
{
    /**
     * Tablas/columnas que apuntan a personas y se re-apuntan al destino.
     *
     * @var array<string, list<string>>
     */
    private const REFERENCIAS = [
        'clientes' => ['persona_id'],
        'colaboradores' => ['persona_id'],
        'identificaciones' => ['persona_id'],
        'domicilios' => ['persona_id'],
        'contactos' => ['persona_id'],
        'referencias' => ['persona_id', 'persona_referencia_id'],
        'relaciones_personas' => ['persona_id', 'persona_relacionada_id'],
        'documentos' => ['persona_id'],
        'consentimientos' => ['persona_id'],
        'bloqueos_personas' => ['persona_id'],
        'invitaciones_registro' => ['persona_id'],
    ];

    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function solicitar(Persona $origen, Persona $destino, string $motivo, User $solicitante): SolicitudFusion
    {
        $this->validarPar($origen, $destino);

        return DB::transaction(function () use ($origen, $destino, $motivo, $solicitante) {
            $solicitud = SolicitudFusion::create([
                'persona_origen_id' => $origen->id,
                'persona_destino_id' => $destino->id,
                'motivo' => $motivo,
                'estado' => 'pendiente',
                'solicitada_por' => $solicitante->id,
            ]);
            $this->auditoria->registrar('personas.fusion.solicitada', $solicitud, null, [
                'origen_uuid' => $origen->uuid, 'destino_uuid' => $destino->uuid, 'motivo' => $motivo,
            ]);

            return $solicitud;
        });
    }

    public function aplicar(SolicitudFusion $solicitud, User $autorizador): SolicitudFusion
    {
        $this->autorizador->verificarAprobacion(
            $autorizador,
            (int) $solicitud->solicitada_por,
            'personas.persona.autorizar_fusion',
            AmbitoOperacion::empresa($solicitud->empresa_id),
        );

        return DB::transaction(function () use ($solicitud, $autorizador) {
            /** @var SolicitudFusion $fila */
            $fila = SolicitudFusion::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== 'pendiente') {
                throw new ReglaNegocioPersonas('La solicitud de fusión ya fue resuelta.', 409);
            }

            // Orden consistente de bloqueo (id ascendente) para evitar deadlocks.
            $personas = Persona::query()->whereIn('id', [$fila->persona_origen_id, $fila->persona_destino_id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $origen = $personas[$fila->persona_origen_id];
            $destino = $personas[$fila->persona_destino_id];
            $this->validarPar($origen, $destino);

            foreach (['clientes', 'colaboradores'] as $rol) {
                if (DB::table($rol)->where('persona_id', $origen->id)->exists() && DB::table($rol)->where('persona_id', $destino->id)->exists()) {
                    throw new ReglaNegocioPersonas("Ambas personas tienen rol en {$rol}: resuelva el rol duplicado antes de fusionar.");
                }
            }

            // Relaciones entre origen y destino quedarían de la persona consigo misma (CHECK):
            // se cierran (vigente=false) y se dejan apuntando a la absorbida como historia.
            DB::table('relaciones_personas')
                ->where(fn ($q) => $q->where(['persona_id' => $origen->id, 'persona_relacionada_id' => $destino->id])
                    ->orWhere(fn ($q) => $q->where(['persona_id' => $destino->id, 'persona_relacionada_id' => $origen->id])))
                ->update(['vigente' => false]);

            // Relaciones vigentes del origen que el destino ya tiene (mismo tipo y contraparte)
            // se cierran para no violar relaciones_personas_vigente_unica al re-apuntar.
            foreach ([['persona_id', 'persona_relacionada_id'], ['persona_relacionada_id', 'persona_id']] as [$propia, $contra]) {
                DB::update(
                    "UPDATE relaciones_personas r SET vigente = false
                      WHERE r.{$propia} = ? AND r.vigente
                        AND EXISTS (SELECT 1 FROM relaciones_personas d
                                     WHERE d.{$propia} = ? AND d.{$contra} = r.{$contra} AND d.tipo = r.tipo AND d.vigente)",
                    [$origen->id, $destino->id]
                );
            }

            $resumen = [];
            foreach (self::REFERENCIAS as $tabla => $columnas) {
                foreach ($columnas as $columna) {
                    $otra = array_values(array_diff($columnas, [$columna]))[0] ?? null;
                    $n = DB::table($tabla)
                        ->where('empresa_id', $origen->empresa_id)
                        ->where($columna, $origen->id)
                        ->when($otra !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull($otra)->orWhere($otra, '<>', $destino->id)))
                        ->update([$columna => $destino->id]);
                    if ($n > 0) {
                        $resumen[$tabla.'.'.$columna] = $n;
                    }
                }
            }
            $n = DB::table('users')->where('persona_id', $origen->id)->update(['persona_id' => $destino->id]);
            if ($n > 0) {
                $resumen['users.persona_id'] = $n;
            }

            $origen->forceFill([
                'estado' => EstadoPersona::Fusionada,
                'fusionada_en' => Carbon::now(),
                'persona_destino_id' => $destino->id,
            ])->save();

            $fila->forceFill([
                'estado' => 'aplicada',
                'autorizada_por' => $autorizador->id,
                'aplicada_en' => Carbon::now(),
                'resumen' => $resumen,
            ])->save();

            $this->auditoria->registrar('personas.fusion.aplicada', $fila, null, [
                'origen_uuid' => $origen->uuid, 'destino_uuid' => $destino->uuid, 'resumen' => $resumen,
            ]);
            $this->outbox->registrar('personas.personas_fusionadas', 'persona', $destino->id, [
                'persona_origen_uuid' => $origen->uuid, 'persona_destino_uuid' => $destino->uuid,
            ]);

            return $fila;
        });
    }

    private function validarPar(Persona $origen, Persona $destino): void
    {
        if ($origen->id === $destino->id) {
            throw new ReglaNegocioPersonas('No se puede fusionar una persona consigo misma.');
        }
        if ($origen->estaFusionada() || $destino->estaFusionada()) {
            throw new ReglaNegocioPersonas('Alguna de las personas ya fue fusionada.');
        }
        if ($origen->tipo !== $destino->tipo) {
            throw new ReglaNegocioPersonas('Solo se fusionan personas del mismo tipo.');
        }
    }
}
