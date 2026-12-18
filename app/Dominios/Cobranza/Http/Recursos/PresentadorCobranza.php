<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Recursos;

use App\Dominios\Cobranza\Modelos\AlertaCobranza;
use App\Dominios\Cobranza\Modelos\AsignacionTareaCobranza;
use App\Dominios\Cobranza\Modelos\ConvenioPago;
use App\Dominios\Cobranza\Modelos\GestionCobranza;
use App\Dominios\Cobranza\Modelos\PagoConvenio;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Cobranza\Modelos\ResultadoGestion;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;
use Illuminate\Support\Facades\DB;

/**
 * Serialización API de Cobranza: solo uuid públicos (nunca id interno), montos como cadena decimal,
 * fechas de negocio Y-m-d e instantes ISO-8601.
 */
final class PresentadorCobranza
{
    /**
     * Número de contrato y nombre del titular ENMASCARADO para listados (nombre de pila completo e
     * iniciales de apellidos: "Juan P. G."); la ficha del cliente muestra el nombre completo con su permiso.
     *
     * @return array{numero_contrato: string|null, cliente_nombre: string|null}
     */
    private static function contrato(?int $creditoId): array
    {
        if ($creditoId === null) {
            return ['numero_contrato' => null, 'cliente_nombre' => null];
        }
        $f = DB::table('creditos as c')->join('personas as p', 'p.id', '=', 'c.persona_id')->where('c.id', $creditoId)
            ->first(['c.numero_contrato', 'p.nombre_completo']);

        return ['numero_contrato' => $f?->numero_contrato, 'cliente_nombre' => $f !== null ? self::nombreEnmascarado((string) $f->nombre_completo) : null];
    }

    public static function nombreEnmascarado(string $nombre): string
    {
        $partes = preg_split('/\s+/u', trim($nombre), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($partes) <= 1) {
            return $nombre;
        }
        $primero = array_shift($partes);

        return $primero.' '.implode(' ', array_map(fn (string $p) => mb_strtoupper(mb_substr($p, 0, 1)).'.', $partes));
    }

    private static function uuid(string $tabla, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $v = DB::table($tabla)->where('id', $id)->value('uuid');

        return $v !== null ? (string) $v : null;
    }

    /** @return array<string, mixed> */
    public static function gestion(GestionCobranza $g): array
    {
        return [
            'uuid' => $g->uuid,
            'credito_uuid' => self::uuid('creditos', $g->credito_id),
            'gestor_uuid' => self::uuid('users', $g->gestor_id),
            'ruta_uuid' => self::uuid('rutas', $g->ruta_id),
            'cobertura_uuid' => self::uuid('coberturas_ruta', $g->cobertura_id),
            'canal' => $g->canal->value,
            'resultado' => $g->resultado_clave,
            'comentario' => $g->comentario,
            'ubicacion' => ServicioGestiones::coordenadas($g),
            'precision_metros' => $g->precision_metros,
            'visita_uuid' => self::uuid('visitas_campo', $g->visita_campo_id),
            'fecha_gestion' => $g->fecha_gestion->toIso8601String(),
            'registrado_en' => $g->registrado_en->toIso8601String(),
            'offline' => $g->offline,
            'uuid_cliente' => $g->uuid_cliente,
            'siguiente_accion' => $g->siguiente_accion,
            'siguiente_accion_fecha' => $g->siguiente_accion_fecha?->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    public static function promesa(PromesaPago $p): array
    {
        return [
            'uuid' => $p->uuid,
            'credito_uuid' => self::uuid('creditos', $p->credito_id),
            ...self::contrato($p->credito_id),
            'gestion_uuid' => self::uuid('gestiones_cobranza', $p->gestion_id),
            'monto' => (string) $p->monto,
            'monto_pagado' => (string) $p->monto_pagado,
            'fecha_registro' => $p->fecha_registro->toDateString(),
            'fecha_compromiso' => $p->fecha_compromiso->toDateString(),
            'dias_tolerancia' => $p->dias_tolerancia,
            'fecha_limite' => $p->fechaLimite()->toDateString(),
            'estado' => $p->estado->value,
            'canal' => $p->canal,
            'comentario' => $p->comentario,
            'registrada_por_uuid' => self::uuid('users', $p->registrada_por),
            'offline' => $p->offline,
            'evaluada_en' => $p->evaluada_en?->toIso8601String(),
            'motivo_cancelacion' => $p->motivo_cancelacion,
            'recordatorio_enviado_en' => $p->recordatorio_enviado_en?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function convenio(ConvenioPago $c): array
    {
        return [
            'uuid' => $c->uuid,
            'folio' => $c->folio,
            'credito_uuid' => self::uuid('creditos', $c->credito_id),
            ...self::contrato($c->credito_id),
            'monto_total' => (string) $c->monto_total,
            'numero_pagos' => $c->numero_pagos,
            'fecha_inicio' => $c->fecha_inicio->toDateString(),
            'dias_tolerancia' => $c->dias_tolerancia,
            'estado' => $c->estado->value,
            'motivo' => $c->motivo,
            'creado_por_uuid' => self::uuid('users', $c->creado_por),
            'autorizado_por_uuid' => self::uuid('users', $c->autorizado_por),
            'autorizado_en' => $c->autorizado_en?->toIso8601String(),
            'documento_uuid' => $c->documento_uuid,
            'cumplido_en' => $c->cumplido_en?->toIso8601String(),
            'roto_en' => $c->roto_en?->toIso8601String(),
            'cancelado_en' => $c->cancelado_en?->toIso8601String(),
            'motivo_cancelacion' => $c->motivo_cancelacion,
            'solicitud_reestructura_uuid' => $c->solicitud_reestructura_uuid,
            'pagos' => PagoConvenio::query()->where('convenio_id', $c->id)->orderBy('numero')->get()->map(fn (PagoConvenio $p) => [
                'numero' => $p->numero,
                'fecha' => $p->fecha->toDateString(),
                'monto' => (string) $p->monto,
                'estado' => $p->estado,
                'monto_cubierto' => (string) $p->monto_cubierto,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function tarea(AsignacionTareaCobranza $t): array
    {
        return [
            'uuid' => $t->uuid,
            'credito_uuid' => self::uuid('creditos', $t->credito_id),
            'volante_uuid' => self::uuid('users', $t->volante_id),
            'cobertura_uuid' => self::uuid('coberturas_ruta', $t->cobertura_id),
            'desde' => $t->desde->toIso8601String(),
            'hasta' => $t->hasta->toIso8601String(),
            'estado' => $t->estado->value,
            'motivo' => $t->motivo,
            'asignada_por_uuid' => self::uuid('users', $t->asignada_por),
            'revocada_en' => $t->revocada_en?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function periodo(PeriodoCobranza $p): array
    {
        return [
            'uuid' => $p->uuid,
            'clave' => $p->clave,
            'nombre' => $p->nombre,
            'desde' => $p->desde->toDateString(),
            'hasta' => $p->hasta->toDateString(),
            'dias_tolerancia_sano' => $p->dias_tolerancia_sano,
            'estado' => $p->estado,
            'generado_en' => $p->generado_en->toIso8601String(),
            'cerrado_en' => $p->cerrado_en?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function resultado(ResultadoGestion $r): array
    {
        return [
            'uuid' => $r->uuid, 'clave' => $r->clave, 'nombre' => $r->nombre, 'es_contacto' => $r->es_contacto,
            'requiere_promesa' => $r->requiere_promesa, 'requiere_siguiente_accion' => $r->requiere_siguiente_accion,
            'activo' => $r->activo, 'orden' => $r->orden,
        ];
    }

    /** @return array<string, mixed> */
    public static function alerta(AlertaCobranza $a): array
    {
        return [
            'uuid' => $a->uuid,
            'tipo' => $a->tipo->value,
            'credito_uuid' => self::uuid('creditos', $a->credito_id),
            'gestor_uuid' => self::uuid('users', $a->gestor_id),
            'sucursal_uuid' => self::uuid('sucursales', $a->sucursal_id),
            'umbral_dias' => $a->umbral_dias,
            'descripcion' => $a->descripcion,
            'datos' => $a->datos,
            'destinatarios' => $a->destinatarios,
            'fecha_negocio' => $a->fecha_negocio->toDateString(),
            'generada_en' => $a->generada_en->toIso8601String(),
        ];
    }
}
