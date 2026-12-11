<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Riesgos\Datos\MotivoRiesgo;
use App\Dominios\Riesgos\Datos\ResultadoEvaluacionRiesgo;
use App\Dominios\Riesgos\Modelos\AlertaRiesgo;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\CoincidenciaLista;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Modelos\EvaluacionRiesgo;
use App\Dominios\Riesgos\Modelos\ListaControl;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use App\Dominios\Riesgos\Modelos\ReglaPoliticaRiesgo;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Representación JSON de Riesgos: uuids (nunca ids internos), montos como cadena, sin credenciales,
 * sin ruta de almacenamiento y sin contenido del reporte de buró.
 */
final class Presentador
{
    private static function fecha(?CarbonInterface $f): ?string
    {
        return $f?->toIso8601String();
    }

    private static function uuidDe(string $clase, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        /** @var class-string<Model> $clase */
        $uuid = PrecargaUuids::uuid((new $clase)->getTable(), $id, fn () => $clase::query()->whereKey($id)->value('uuid'));

        return is_string($uuid) ? $uuid : null;
    }

    /** @return array<string, mixed> */
    public static function proveedor(CatalogoProveedorBuro $p): array
    {
        return ['clave' => $p->clave->value, 'nombre' => $p->nombre, 'hosts_permitidos' => $p->hosts_permitidos, 'requiere_credenciales' => $p->requiere_credenciales];
    }

    /** @return array<string, mixed> */
    public static function configuracion(ConfiguracionBuroEmpresa $c): array
    {
        return [
            'uuid' => $c->uuid,
            'proveedor' => $c->proveedor->clave->value,
            'ambiente' => $c->ambiente->value,
            'endpoint_base' => $c->endpoint_base,
            'activo' => $c->activo,
            'limite_consultas_dia' => $c->limite_consultas_dia,
            'costo_consulta' => (string) $c->costo_consulta,
            'ventana_reutilizacion_dias' => $c->ventana_reutilizacion_dias,
            'credenciales_capturadas' => $c->credencialesCapturadas(),
            'actualizado_en' => self::fecha($c->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function consulta(ConsultaBuro $c, bool $detalle = false, ?bool $reutilizada = null): array
    {
        $r = [
            'uuid' => $c->uuid,
            'folio' => $c->folio,
            'persona_uuid' => $c->persona->uuid,
            'proveedor' => $c->proveedor->clave->value,
            'ambiente' => $c->ambiente->value,
            'tipo' => $c->tipo->value,
            'estado' => $c->estado->value,
            'forzada' => $c->forzada,
            'codigo_error' => $c->codigo_error,
            'mensaje_error' => $c->mensaje_error,
            'resumen' => [
                'score' => $c->score,
                'num_cuentas_abiertas' => $c->num_cuentas_abiertas,
                'saldo_total' => $c->saldo_total === null ? null : (string) $c->saldo_total,
                'peor_atraso_dias' => $c->peor_atraso_dias,
                'mop_maximo' => $c->mop_maximo,
                'consultas_6m' => $c->consultas_6m,
                'alertas' => $c->alertas,
                'hit_pld' => $c->hit_pld,
            ],
            'reporte_disponible' => $c->reporte_sha256 !== null,
            'costo' => (string) $c->costo,
            'solicitada_en' => self::fecha($c->solicitada_en),
            'respondida_en' => self::fecha($c->respondida_en),
        ];
        if ($reutilizada !== null) {
            $r['reutilizada'] = $reutilizada;
        }
        if ($detalle) {
            $r += [
                'folio_proveedor' => $c->folio_proveedor,
                'solicitud_credito_uuid' => self::uuidDe(SolicitudCredito::class, $c->solicitud_credito_id),
                'consentimiento_uuid' => self::uuidDe(Consentimiento::class, $c->consentimiento_id),
                'reporte_sha256' => $c->reporte_sha256,
                'reporte_bytes' => $c->reporte_bytes,
                'duracion_ms' => $c->duracion_ms,
            ];
        }

        return $r;
    }

    /** @return array<string, mixed> */
    public static function politica(PoliticaRiesgo $p): array
    {
        return [
            'uuid' => $p->uuid,
            'clave' => $p->clave,
            'version' => $p->version,
            'nombre' => $p->nombre,
            'descripcion' => $p->descripcion,
            'producto_uuid' => self::uuidDe(ProductoCrediticio::class, $p->producto_crediticio_id),
            'estado' => $p->estado->value,
            'resultado_dato_faltante' => $p->resultado_dato_faltante->value,
            'publicada_en' => self::fecha($p->publicada_en),
            'retirada_en' => self::fecha($p->retirada_en),
            'reglas' => $p->relationLoaded('reglas') ? $p->reglas->map(fn (ReglaPoliticaRiesgo $r) => [
                'orden' => $r->orden,
                'clave' => $r->clave,
                'variable' => $r->variable->value,
                'operador' => $r->operador->value,
                'valor' => (string) $r->valor->strippedOfTrailingZeros(),
                'resultado_incumplimiento' => $r->resultado_incumplimiento->value,
                'explicacion' => $r->explicacion,
            ])->all() : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function resultadoEvaluacion(ResultadoEvaluacionRiesgo $r): array
    {
        return [
            'uuid' => $r->evaluacionUuid,
            'resultado' => $r->resultado->value,
            'motivos' => array_map(fn (MotivoRiesgo $m) => $m->aArreglo(), $r->motivos),
            'variables' => $r->variables,
            'politica' => ['uuid' => $r->politicaUuid, 'clave' => $r->politicaClave, 'version' => $r->politicaVersion],
            'consulta_buro_uuid' => self::uuidDe(ConsultaBuro::class, $r->consultaBuroId),
        ];
    }

    /** @return array<string, mixed> */
    public static function evaluacion(EvaluacionRiesgo $e): array
    {
        return [
            'uuid' => $e->uuid,
            'persona_uuid' => self::uuidDe(Persona::class, $e->persona_id),
            'solicitud_credito_uuid' => self::uuidDe(SolicitudCredito::class, $e->solicitud_credito_id),
            'resultado' => $e->resultado->value,
            'motivos' => $e->motivos,
            'variables' => $e->variables,
            'politica' => ['uuid' => $e->politica->uuid, 'clave' => $e->politica->clave, 'version' => $e->politica->version],
            'consulta_buro_uuid' => self::uuidDe(ConsultaBuro::class, $e->consulta_buro_id),
            'evaluado_en' => self::fecha($e->evaluado_en),
        ];
    }

    /** @return array<string, mixed> */
    public static function alerta(AlertaRiesgo $a): array
    {
        return [
            'uuid' => $a->uuid,
            'tipo' => $a->tipo->value,
            'severidad' => $a->severidad->value,
            'persona_uuid' => self::uuidDe(Persona::class, $a->persona_id),
            'descripcion' => $a->descripcion,
            'datos' => $a->datos,
            'estado' => $a->estado->value,
            'detectada_en' => self::fecha($a->detectada_en),
            'atendida_en' => self::fecha($a->atendida_en),
            'comentario_atencion' => $a->comentario_atencion,
        ];
    }

    /** @return array<string, mixed> */
    public static function lista(ListaControl $l): array
    {
        return [
            'uuid' => $l->uuid,
            'tipo' => $l->tipo->value,
            'nombre' => $l->nombre,
            'fuente' => $l->fuente,
            'archivo_nombre' => $l->archivo_nombre,
            'archivo_sha256' => $l->archivo_sha256,
            'total_registros' => $l->total_registros,
            'registros_rechazados' => $l->registros_rechazados,
            'activa' => $l->activa,
            'importada_en' => self::fecha($l->importada_en),
        ];
    }

    /** @return array<string, mixed> */
    public static function coincidencia(CoincidenciaLista $c): array
    {
        return [
            'uuid' => $c->uuid,
            'persona' => ['uuid' => $c->persona->uuid, 'nombre' => $c->persona->nombre_completo],
            'lista' => ['uuid' => $c->lista->uuid, 'tipo' => $c->lista->tipo->value, 'nombre' => $c->lista->nombre],
            'registro' => [
                'nombre' => $c->registro->nombre,
                'fecha_nacimiento' => $c->registro->fecha_nacimiento?->format('Y-m-d'),
                'referencia_externa' => $c->registro->referencia_externa,
                'datos' => $c->registro->datos,
            ],
            'similitud' => (string) $c->similitud,
            'criterios' => $c->criterios,
            'estado' => $c->estado->value,
            'detectada_en' => self::fecha($c->detectada_en),
            'revisada_en' => self::fecha($c->revisada_en),
            'comentario_revision' => $c->comentario_revision,
            'bloqueo_uuid' => self::uuidDe(BloqueoPersona::class, $c->bloqueo_persona_id),
        ];
    }
}
