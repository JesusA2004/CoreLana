<?php

namespace App\Dominios\Personas\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Contacto;
use App\Dominios\Personas\Modelos\Documento;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Personas\Modelos\Identificacion;
use App\Dominios\Personas\Modelos\InvitacionRegistro;
use App\Dominios\Personas\Modelos\Puesto;
use App\Dominios\Personas\Modelos\Referencia;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Dominios\Personas\Modelos\SolicitudFusion;
use App\Dominios\Personas\Servicios\Enmascarador;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Representación pública (solo uuids, PII enmascarada) de las entidades del dominio
 * distintas de Persona. Un único mapeador evita divergencias de enmascarado.
 */
final class DatoPersonaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ver = (bool) $request->attributes->get('personas.ver_sensibles', false);
        $r = $this->resource;

        return match (true) {
            $r instanceof Cliente => [
                'uuid' => $r->uuid,
                'persona_uuid' => $r->persona->uuid,
                'nombre_completo' => $r->persona->nombre_completo,
                'numero_cliente' => $r->numero_cliente,
                'segmento' => $r->segmento,
                'clasificacion' => $r->clasificacion,
                'ciclo' => $r->ciclo,
                'estado' => $r->estado->value,
                'alta_en' => $r->alta_en?->toIso8601String(),
            ],
            $r instanceof Colaborador => [
                'uuid' => $r->uuid,
                'persona_uuid' => $r->persona->uuid,
                'nombre_completo' => $r->persona->nombre_completo,
                'numero_empleado' => $r->numero_empleado,
                'puesto' => $r->puesto === null ? null : ['uuid' => $r->puesto->uuid, 'nombre' => $r->puesto->nombre],
                'fecha_alta' => $r->fecha_alta->toDateString(),
                'fecha_baja' => $r->fecha_baja?->toDateString(),
                'estado' => $r->estado->value,
                'origen' => $r->origen->value,
                'sincronizado_en' => $r->sincronizado_en?->toIso8601String(),
                'tiene_usuario' => $r->usuario_id !== null,
                'usuario_uuid' => $r->usuario_id !== null ? User::query()->whereKey($r->usuario_id)->value('uuid') : null,
                'sucursal_uuid' => $r->sucursal_id !== null ? Sucursal::query()->whereKey($r->sucursal_id)->value('uuid') : null,
            ],
            $r instanceof Puesto => ['uuid' => $r->uuid, 'clave' => $r->clave, 'nombre' => $r->nombre, 'activo' => $r->activo, 'de_people' => $r->people_id !== null],
            $r instanceof Domicilio => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'calle' => $r->calle,
                'numero_exterior' => $r->getAttribute('numero_exterior'),
                'numero_interior' => $r->getAttribute('numero_interior'),
                'colonia' => $r->getAttribute('colonia'),
                'codigo_postal' => $r->getAttribute('codigo_postal'),
                'municipio' => $r->getAttribute('municipio'),
                'estado' => $r->getAttribute('estado'),
                'pais' => $r->getAttribute('pais'),
                'vigente' => $r->vigente,
                'ubicacion' => $r->coordenadas(),
                'precision_metros' => $r->getAttribute('precision_metros') !== null ? (string) $r->getAttribute('precision_metros') : null,
                'origen_ubicacion' => $r->getAttribute('origen_ubicacion'),
            ],
            $r instanceof Contacto => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'valor' => $ver ? $r->valor_cifrado : Enmascarador::contacto($r->tipo, $r->valor_cifrado),
                'etiqueta' => $r->etiqueta,
                'principal' => $r->principal,
                'verificado' => $r->verificado_en !== null,
                'vigente' => $r->vigente,
            ],
            $r instanceof Identificacion => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'numero' => $ver ? $r->numero_cifrado : Enmascarador::ultimos($r->numero_cifrado, 4),
                'emisor' => $r->emisor,
                'vigente_hasta' => $r->vigente_hasta?->toDateString(),
                'principal' => $r->principal,
            ],
            $r instanceof Referencia => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'nombre' => $r->nombre,
                'parentesco' => $r->getAttribute('parentesco'),
                'telefono' => $ver ? $r->telefono_cifrado : Enmascarador::telefono($r->telefono_cifrado),
                'resultado_verificacion' => $r->getAttribute('resultado_verificacion'),
            ],
            $r instanceof RelacionPersona => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'persona_uuid' => $r->persona()->value('uuid'),
                'persona_relacionada_uuid' => $r->personaRelacionada()->value('uuid'),
                'detalle' => $r->getAttribute('detalle'),
                'vigente' => $r->vigente,
            ],
            $r instanceof Documento => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'nombre_original' => $r->nombre_original,
                'mime' => $r->mime,
                'tamano_bytes' => $r->tamano_bytes,
                'hash_sha256' => $r->hash_sha256,
                'estado' => $r->estado,
                'validado_en' => $r->validado_en?->toIso8601String(),
            ],
            $r instanceof Consentimiento => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo,
                'version_texto' => $r->version_texto,
                'medio' => $r->getAttribute('medio'),
                'otorgado_en' => $r->otorgado_en->toIso8601String(),
                'revocado_en' => $r->revocado_en?->toIso8601String(),
                'vigente' => $r->revocado_en === null,
            ],
            $r instanceof BloqueoPersona => [
                'uuid' => $r->uuid,
                'tipo' => $r->tipo->value,
                'motivo' => $r->motivo,
                'alcance' => $r->alcance->value,
                'operaciones' => $r->operaciones,
                'vigente_desde' => $r->vigente_desde->toIso8601String(),
                'vigente_hasta' => $r->vigente_hasta?->toIso8601String(),
                'origen' => $r->origen,
                'referencia' => $r->referencia_tipo ? ['tipo' => $r->referencia_tipo, 'uuid' => $r->referencia_uuid] : null,
                'levantado_en' => $r->levantado_en?->toIso8601String(),
                'motivo_levantamiento' => $r->motivo_levantamiento,
            ],
            $r instanceof InvitacionRegistro => [
                'uuid' => $r->uuid,
                'codigo_corto' => $r->codigo_corto,
                'estado' => $r->estado(),
                'expira_en' => $r->expira_en->toIso8601String(),
                'usado_en' => $r->usado_en?->toIso8601String(),
                'revocado_en' => $r->revocado_en?->toIso8601String(),
                'intentos_fallidos' => $r->intentos_fallidos,
            ],
            $r instanceof SolicitudFusion => [
                'uuid' => $r->uuid,
                'estado' => $r->estado,
                'resumen' => $r->resumen,
            ],
            default => throw new LogicException('Recurso no soportado: '.get_debug_type($r)),
        };
    }
}
