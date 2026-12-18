<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Comunicaciones\Datos\ContenidoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Revisiones\Enums\EstadoCasoRevision;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SLA y escalamiento (Comunicaciones, bandeja + push, una sola vez por caso y nivel):
 *  - nivel 1 al vencer (vence_en ≤ ahora): aviso al asignado o a los supervisores de la sucursal;
 *  - nivel 2 cuando sigue vigente tras horas_escalamiento adicionales: aviso a gerencia.
 * Resumen diario: a cada supervisor, abiertos y vencidos de sus sucursales.
 * Las claves de idempotencia hacen que reejecutar el comando nunca duplique avisos.
 */
final class EscalamientoCasos
{
    public function __construct(
        private readonly ServicioNotificaciones $notificaciones,
        private readonly DestinatariosCasos $destinatarios,
        private readonly PoliticasSla $sla,
        private readonly IndiceCasosRevision $indice,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /** @return array{nivel_1: int, nivel_2: int} casos escalados por nivel */
    public function escalar(?CarbonImmutable $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();
        $conteo = ['nivel_1' => 0, 'nivel_2' => 0];

        $vencidos = CasoRevision::query()->whereIn('estado', EstadoCasoRevision::vigentes())
            ->where('vence_en', '<=', $ahora)->where('nivel_escalamiento', '<', 2)->lazyById(200, 'id');

        foreach ($vencidos as $caso) {
            $politica = $this->sla->de($caso->tipo);
            $nivel = $caso->vence_en->addHours($politica['horas_escalamiento'])->lessThanOrEqualTo($ahora) ? 2 : 1;
            if ($nivel <= $caso->nivel_escalamiento) {
                continue;
            }
            $destinatarios = DB::transaction(function () use ($caso, $nivel, $ahora): array {
                /** @var CasoRevision|null $c */
                $c = CasoRevision::query()->whereKey($caso->id)->lockForUpdate()->first();
                if ($c === null || ! $c->estado->vigente() || $c->nivel_escalamiento >= $nivel) {
                    return [];
                }
                $ids = $nivel === 1 ? $this->destinatarios->supervisores($c) : array_values(array_unique([...$this->destinatarios->gerentes($c), ...$this->destinatarios->supervisores($c)]));
                $c->forceFill(['nivel_escalamiento' => $nivel, 'escalado_en' => $ahora])->save();
                $this->indice->historial($c, 'escalado', $c->estado, null, ['nivel' => $nivel, 'destinatarios' => count($ids)]);

                return $ids;
            });
            if ($destinatarios === []) {
                continue;
            }
            $conteo['nivel_'.$nivel]++;
            foreach ($destinatarios as $usuarioId) {
                $this->avisar($usuarioId, $caso, $nivel);
            }
        }

        return $conteo;
    }

    /** @return int avisos enviados */
    public function resumenDiario(?CarbonImmutable $ahora = null): int
    {
        $ahora ??= CarbonImmutable::now();
        $porSucursal = CasoRevision::query()->toBase()->whereIn('estado', EstadoCasoRevision::vigentes())
            ->groupBy('sucursal_id')
            ->selectRaw('sucursal_id, count(*) AS abiertos, count(*) FILTER (WHERE vence_en <= ?) AS vencidos, min(ocurrido_en) AS mas_antiguo', [$ahora])
            ->get();

        /** @var array<int, array{abiertos: int, vencidos: int}> $porUsuario */
        $porUsuario = [];
        $empresaId = $this->contexto->idRequerido();
        foreach ($porSucursal as $fila) {
            foreach ($this->destinatarios->supervisoresDeSucursal($empresaId, $fila->sucursal_id === null ? null : (int) $fila->sucursal_id) as $id) {
                $porUsuario[$id] ??= ['abiertos' => 0, 'vencidos' => 0];
                $porUsuario[$id]['abiertos'] += (int) $fila->abiertos;
                $porUsuario[$id]['vencidos'] += (int) $fila->vencidos;
            }
        }

        $fecha = $ahora->toDateString();
        $enviados = 0;
        foreach ($porUsuario as $usuarioId => $t) {
            $contenido = new ContenidoNotificacion(
                'Resumen de casos en revisión',
                "Tienes {$t['abiertos']} casos en revisión abiertos, {$t['vencidos']} fuera de SLA.",
                CategoriaNotificacion::AlertaOperativa,
            );
            try {
                $this->notificaciones->notificar(DestinatarioNotificacion::usuario($usuarioId), $contenido, [],
                    [CanalNotificacion::InApp, CanalNotificacion::Push], 'revisiones.resumen_diario:'.$fecha, PrioridadNotificacion::Normal,
                    ['pantalla' => 'bandeja_revisiones'], 'revisiones.resumen_diario');
                $enviados++;
            } catch (ErrorComunicaciones $e) {
                Log::warning('revisiones.resumen.notificacion_omitida', ['usuario' => $usuarioId, 'motivo' => $e->getMessage()]);
            }
        }

        return $enviados;
    }

    private function avisar(int $usuarioId, CasoRevision $caso, int $nivel): void
    {
        $titulo = $nivel === 1 ? 'Caso en revisión fuera de SLA' : 'Escalamiento: caso en revisión sin atender';
        $contenido = new ContenidoNotificacion($titulo, mb_substr($caso->resumen, 0, 300), CategoriaNotificacion::AlertaOperativa);
        try {
            $this->notificaciones->notificar(DestinatarioNotificacion::usuario($usuarioId), $contenido, [],
                [CanalNotificacion::InApp, CanalNotificacion::Push], 'revisiones.escalamiento:'.$caso->uuid.':'.$nivel, PrioridadNotificacion::Alta,
                ['pantalla' => 'caso_revision', 'caso_uuid' => $caso->uuid, 'tipo' => $caso->tipo, 'nivel' => $nivel],
                'revisiones.escalamiento');
        } catch (ErrorComunicaciones $e) {
            Log::warning('revisiones.escalamiento.notificacion_omitida', ['caso' => $caso->uuid, 'usuario' => $usuarioId, 'motivo' => $e->getMessage()]);
        }
    }
}
