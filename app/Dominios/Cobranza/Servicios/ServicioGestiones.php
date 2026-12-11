<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Datos\DatosGestion;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Modelos\GestionCobranza;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Facades\DB;

/**
 * Registro de gestiones de cobranza (bitácora inmutable).
 *
 *  - Idempotente por uuid_cliente (la app genera el uuid; reenviar devuelve la original).
 *  - Resultado del catálogo de la empresa. En línea (estricto) un resultado desconocido es 422; en una
 *    operación offline se guarda como "otro" con observación (nunca se descarta lo capturado).
 *  - Atribución: gestor = quien gestionó; ruta del crédito y cobertura de volante vigente (si la hay).
 *  - Si trae promesa, la registra en la misma transacción (ServicioPromesas) ligada a la gestión.
 */
final class ServicioGestiones
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly CatalogoResultadosGestion $catalogo,
        private readonly ServicioPromesas $promesas,
        private readonly ResolutorCoberturaRuta $coberturas,
    ) {}

    /**
     * @return array{gestion: GestionCobranza, repetida: bool, promesa: PromesaPago|null, observaciones: list<array{codigo: string, mensaje: string}>}
     */
    public function registrar(User $gestor, DatosGestion $d, bool $estricto = true): array
    {
        if ($d->uuidCliente !== null) {
            /** @var GestionCobranza|null $existente */
            $existente = GestionCobranza::query()->where('uuid_cliente', $d->uuidCliente)->first();
            if ($existente !== null) {
                /** @var PromesaPago|null $promesa */
                $promesa = PromesaPago::query()->where('gestion_id', $existente->id)->first();

                return ['gestion' => $existente, 'repetida' => true, 'promesa' => $promesa, 'observaciones' => []];
            }
        }

        $observaciones = [];
        $resultado = $this->catalogo->porClave($d->resultado);
        if ($resultado === null || ! $resultado->activo) {
            if ($estricto) {
                throw new ErrorCobranza('resultado_invalido', 'El resultado de gestión no existe o está inactivo.', ['resultado' => ['Resultado desconocido.']]);
            }
            $observaciones[] = ['codigo' => 'resultado_desconocido', 'mensaje' => "Resultado \"{$d->resultado}\" desconocido: se registró como sin clasificar."];
            $resultado = $this->catalogo->sinClasificar();
        }

        return DB::transaction(function () use ($gestor, $d, $resultado, $observaciones): array {
            /** @var Credito $credito */
            $credito = Credito::query()->whereKey($d->creditoId)->lockForUpdate()->firstOrFail();

            $coberturaId = null;
            if ($credito->ruta_id !== null) {
                $ruta = Ruta::query()->find($credito->ruta_id);
                $coberturaId = $ruta !== null ? $this->coberturas->coberturaDeVolante($ruta, $gestor->id, $d->fechaGestion)?->id : null;
            }

            $ubicacion = null;
            if ($d->latitud !== null && $d->longitud !== null) {
                // EWKT: PostgreSQL lo convierte a geography al insertar (parámetro enlazado, sin SQL dinámico).
                $ubicacion = sprintf('SRID=4326;POINT(%.8F %.8F)', $d->longitud, $d->latitud);
            }

            $gestion = new GestionCobranza;
            $gestion->forceFill([
                'credito_id' => $credito->id,
                'persona_id' => $credito->persona_id,
                'gestor_id' => $gestor->id,
                'sucursal_id' => $credito->sucursal_id,
                'ruta_id' => $credito->ruta_id,
                'cobertura_id' => $coberturaId,
                'canal' => $d->canal,
                'resultado_id' => $resultado->id,
                'resultado_clave' => $resultado->clave,
                'comentario' => $d->comentario !== null ? mb_substr($d->comentario, 0, 2000) : null,
                'ubicacion' => $ubicacion,
                'precision_metros' => $d->precisionMetros,
                'visita_campo_id' => $d->visitaCampoId,
                'fecha_gestion' => $d->fechaGestion,
                'offline' => $d->offline,
                'uuid_cliente' => $d->uuidCliente,
                'operacion_offline_id' => $d->operacionOfflineId,
                'siguiente_accion' => $d->siguienteAccion,
                'siguiente_accion_fecha' => $d->siguienteAccionFecha,
            ])->save();
            $gestion->refresh();

            $promesa = null;
            if ($d->promesa !== null) {
                [$promesa, , $obs] = $this->promesas->registrar($gestor, $credito, $d->promesa, $d->canal->value, $gestion->id, $d->offline,
                    $d->uuidCliente !== null ? self::uuidDerivado($d->uuidCliente) : null, $d->offline ? $d->fechaGestion : null);
                $observaciones = [...$observaciones, ...$obs];
            } elseif ($resultado->requiere_promesa) {
                $observaciones[] = ['codigo' => 'promesa_faltante', 'mensaje' => 'El resultado indica promesa pero no se capturó monto y fecha.'];
            }

            $this->auditoria->registrar('cobranza.gestion.registrada', $gestion, null, [
                'canal' => $d->canal->value, 'resultado' => $resultado->clave, 'offline' => $d->offline,
            ], ['credito_uuid' => $credito->uuid]);
            $this->outbox->registrar('cobranza.gestion_registrada', 'gestion_cobranza', $gestion->id, [
                'version' => 1,
                'gestion_uuid' => $gestion->uuid,
                'credito_uuid' => $credito->uuid,
                'gestor_uuid' => $gestor->uuid,
                'canal' => $d->canal->value,
                'resultado' => $resultado->clave,
                'es_contacto' => $resultado->es_contacto,
                'promesa_uuid' => $promesa?->uuid,
                'fecha_gestion' => $gestion->fecha_gestion->toIso8601String(),
                'offline' => $d->offline,
            ]);

            return ['gestion' => $gestion, 'repetida' => false, 'promesa' => $promesa, 'observaciones' => $observaciones];
        });
    }

    /**
     * Coordenadas de la gestión (null si no tiene).
     *
     * @return array{latitud: float, longitud: float}|null
     */
    public static function coordenadas(GestionCobranza $g): ?array
    {
        $f = DB::selectOne('SELECT ST_Y(ubicacion::geometry) AS lat, ST_X(ubicacion::geometry) AS lng FROM gestiones_cobranza WHERE id = ? AND ubicacion IS NOT NULL', [$g->id]);

        return $f === null ? null : ['latitud' => (float) $f->lat, 'longitud' => (float) $f->lng];
    }

    /** uuid determinista de la promesa capturada dentro de una gestión (idempotencia). */
    public static function uuidDerivado(string $uuidCliente): string
    {
        $h = md5('promesa:'.$uuidCliente);

        return sprintf('%s-%s-5%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), dechex(8 + (hexdec($h[16]) & 3)).substr($h, 17, 3), substr($h, 20, 12));
    }
}
