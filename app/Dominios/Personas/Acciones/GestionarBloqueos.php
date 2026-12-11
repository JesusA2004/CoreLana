<?php

namespace App\Dominios\Personas\Acciones;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Enums\AlcanceBloqueo;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alta y levantamiento de bloqueos. Nunca se borran. Ambas operaciones se auditan y
 * publican evento outbox (personas.persona_bloqueada / personas.bloqueo_levantado).
 * La autorización (permiso personas.bloqueo.crear / personas.bloqueo.levantar) la
 * hace quien invoca (controlador o proceso automático con su propio control).
 */
final class GestionarBloqueos
{
    public function __construct(
        private readonly HasherPii $hasher,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  list<string>|null  $operaciones
     */
    public function bloquear(
        Persona $persona,
        TipoBloqueo $tipo,
        string $motivo,
        AlcanceBloqueo $alcance = AlcanceBloqueo::Empresa,
        ?Carbon $vigenteDesde = null,
        ?Carbon $vigenteHasta = null,
        ?array $operaciones = null,
        string $origen = 'manual',
        ?string $referenciaTipo = null,
        ?string $referenciaUuid = null,
        ?int $autorizadoPor = null,
    ): BloqueoPersona {
        if ($persona->estaFusionada()) {
            throw new ReglaNegocioPersonas('No se puede bloquear una persona fusionada; bloquee a la persona destino.');
        }

        return DB::transaction(function () use ($persona, $tipo, $motivo, $alcance, $vigenteDesde, $vigenteHasta, $operaciones, $origen, $referenciaTipo, $referenciaUuid, $autorizadoPor) {
            $corporativoId = null;
            $hash = null;
            if ($alcance === AlcanceBloqueo::Corporativo) {
                $corporativoId = Empresa::query()->whereKey($persona->empresa_id)->value('corporativo_id');
                if ($corporativoId === null) {
                    throw new ReglaNegocioPersonas('La empresa no pertenece a un corporativo: use alcance empresa.');
                }
                [$doc, $valor] = $this->documentoPrincipal($persona);
                $hash = $this->hasher->hashCorporativo($doc, $valor, (int) $corporativoId);
            }

            $bloqueo = BloqueoPersona::create([
                'persona_id' => $persona->id,
                'tipo' => $tipo,
                'motivo' => $motivo,
                'alcance' => $alcance,
                'corporativo_id' => $corporativoId,
                'hash_corporativo' => $hash,
                'operaciones' => $operaciones,
                'vigente_desde' => $vigenteDesde ?? Carbon::now(),
                'vigente_hasta' => $vigenteHasta,
                'origen' => $origen,
                'referencia_tipo' => $referenciaTipo,
                'referencia_uuid' => $referenciaUuid,
                'autorizado_por' => $autorizadoPor,
            ]);

            $this->auditoria->registrar('personas.bloqueo.creado', $bloqueo, null, [
                'persona_uuid' => $persona->uuid, 'tipo' => $tipo->value, 'alcance' => $alcance->value, 'origen' => $origen,
            ]);
            $this->outbox->registrar('personas.persona_bloqueada', 'bloqueo_persona', $bloqueo->id, [
                'bloqueo_uuid' => $bloqueo->uuid, 'persona_uuid' => $persona->uuid, 'tipo' => $tipo->value, 'alcance' => $alcance->value,
            ]);

            return $bloqueo;
        });
    }

    public function levantar(BloqueoPersona $bloqueo, string $motivo, ?int $usuarioId): BloqueoPersona
    {
        return DB::transaction(function () use ($bloqueo, $motivo, $usuarioId) {
            /** @var BloqueoPersona $fila */
            $fila = BloqueoPersona::query()->whereKey($bloqueo->id)->lockForUpdate()->firstOrFail();
            if ($fila->levantado_en !== null) {
                throw new ReglaNegocioPersonas('El bloqueo ya fue levantado.', 409);
            }

            $fila->forceFill([
                'levantado_en' => Carbon::now(),
                'levantado_por' => $usuarioId,
                'motivo_levantamiento' => $motivo,
            ])->save();

            $this->auditoria->registrar('personas.bloqueo.levantado', $fila, ['levantado_en' => null], [
                'levantado_en' => $fila->levantado_en?->toIso8601String(), 'motivo' => $motivo,
            ]);
            $this->outbox->registrar('personas.bloqueo_levantado', 'bloqueo_persona', $fila->id, ['bloqueo_uuid' => $fila->uuid]);

            return $fila;
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function documentoPrincipal(Persona $persona): array
    {
        $fisica = $persona->fisica;
        if ($fisica?->curp_cifrado) {
            return ['curp', $fisica->curp_cifrado];
        }
        $rfc = $fisica !== null ? $fisica->rfc_cifrado : $persona->moral?->rfc_cifrado;
        if ($rfc) {
            return ['rfc', $rfc];
        }

        throw new ReglaNegocioPersonas('El bloqueo corporativo requiere que la persona tenga CURP o RFC registrado.');
    }
}
