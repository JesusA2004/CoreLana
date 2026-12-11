<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\Periodicidad;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alta, edición, pausa y reanudación de programaciones de recordatorio (auditadas).
 */
final class ServicioProgramaciones
{
    public function __construct(
        private readonly ResolutorPlantillas $plantillas,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  validados por el controlador
     */
    public function crear(array $datos, int $usuarioId): ProgramacionRecordatorio
    {
        $atributos = $this->normalizar($datos);

        return DB::transaction(function () use ($atributos, $usuarioId): ProgramacionRecordatorio {
            $p = ProgramacionRecordatorio::query()->create($atributos + ['activa' => true, 'creada_por' => $usuarioId, 'actualizada_por' => $usuarioId]);
            $this->auditoria->registrar('comunicaciones.programacion.creada', $p, null, $this->resumen($p));

            return $p;
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function actualizar(ProgramacionRecordatorio $p, array $datos, int $usuarioId): ProgramacionRecordatorio
    {
        $atributos = $this->normalizar($datos + $this->atributosActuales($p));

        return DB::transaction(function () use ($p, $atributos, $usuarioId): ProgramacionRecordatorio {
            $antes = $this->resumen($p);
            $p->fill($atributos + ['actualizada_por' => $usuarioId])->save();
            $this->auditoria->registrar('comunicaciones.programacion.editada', $p, $antes, $this->resumen($p));

            return $p;
        });
    }

    public function pausar(ProgramacionRecordatorio $p, int $usuarioId): ProgramacionRecordatorio
    {
        return $this->cambiarEstado($p, false, $usuarioId);
    }

    public function reanudar(ProgramacionRecordatorio $p, int $usuarioId): ProgramacionRecordatorio
    {
        return $this->cambiarEstado($p, true, $usuarioId);
    }

    private function cambiarEstado(ProgramacionRecordatorio $p, bool $activa, int $usuarioId): ProgramacionRecordatorio
    {
        return DB::transaction(function () use ($p, $activa, $usuarioId): ProgramacionRecordatorio {
            $p->fill([
                'activa' => $activa,
                'pausada_en' => $activa ? null : CarbonImmutable::now(),
                'actualizada_por' => $usuarioId,
            ])->save();
            $this->auditoria->registrar($activa ? 'comunicaciones.programacion.reanudada' : 'comunicaciones.programacion.pausada', $p);

            return $p;
        });
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function normalizar(array $d): array
    {
        $clave = (string) $d['plantilla_clave'];
        if (! $this->plantillas->existe($clave)) {
            throw new ErrorComunicaciones("No existe la plantilla {$clave}.");
        }

        $canales = array_values(array_unique(array_map(fn ($c) => CanalNotificacion::from((string) $c)->value, (array) $d['canales'])));
        if ($canales === []) {
            throw new ErrorComunicaciones('Indique al menos un canal.');
        }

        $filtro = FiltroAudienciaRecordatorio::desdeArreglo((array) ($d['audiencia'] ?? []));
        if (! $filtro->tieneCriterioTemporal()) {
            throw new ErrorComunicaciones('La audiencia requiere al menos un criterio de vencimiento (días antes, días después o rango de atraso).');
        }
        if ($filtro->atrasoMinimo !== null && $filtro->atrasoMaximo !== null && $filtro->atrasoMinimo > $filtro->atrasoMaximo) {
            throw new ErrorComunicaciones('El rango de días de atraso es inválido.');
        }
        $this->validarReferencias($filtro);

        $periodicidad = Periodicidad::from((string) $d['periodicidad']);
        $hora = self::hora((string) $d['hora']);
        $inicio = self::hora((string) ($d['ventana_inicio'] ?? $hora));
        $fin = self::hora((string) ($d['ventana_fin'] ?? '21:00'));
        if (! ($inicio <= $hora && $hora < $fin)) {
            throw new ErrorComunicaciones('La hora de envío debe quedar dentro de la ventana de envío.');
        }

        $diaSemana = $periodicidad === Periodicidad::Semanal ? (int) ($d['dia_semana'] ?? 0) : null;
        $diaMes = $periodicidad === Periodicidad::Mensual ? (int) ($d['dia_mes'] ?? 0) : null;
        if ($diaSemana !== null && ($diaSemana < 1 || $diaSemana > 7)) {
            throw new ErrorComunicaciones('La periodicidad semanal requiere dia_semana 1..7.');
        }
        if ($diaMes !== null && ($diaMes < 1 || $diaMes > 31)) {
            throw new ErrorComunicaciones('La periodicidad mensual requiere dia_mes 1..31.');
        }

        $desde = (string) ($d['vigente_desde'] ?? CarbonImmutable::now()->toDateString());
        $hasta = isset($d['vigente_hasta']) ? (string) $d['vigente_hasta'] : null;
        if ($hasta !== null && $hasta < $desde) {
            throw new ErrorComunicaciones('La vigencia final debe ser posterior a la inicial.');
        }

        return [
            'nombre' => (string) $d['nombre'],
            'plantilla_clave' => $clave,
            'canales' => $canales,
            'audiencia' => $filtro->aArreglo(),
            'periodicidad' => $periodicidad,
            'hora' => $hora,
            'dia_semana' => $diaSemana,
            'dia_mes' => $diaMes,
            'ventana_inicio' => $inicio,
            'ventana_fin' => $fin,
            'limite_por_cliente_dia' => (int) ($d['limite_por_cliente_dia'] ?? 1),
            'vigente_desde' => $desde,
            'vigente_hasta' => $hasta,
        ];
    }

    private function validarReferencias(FiltroAudienciaRecordatorio $f): void
    {
        if ($f->sucursales !== [] && Sucursal::query()->whereIn('uuid', $f->sucursales)->count() !== count(array_unique($f->sucursales))) {
            throw new ErrorComunicaciones('Alguna sucursal de la audiencia no existe en la empresa.');
        }

        if ($f->productos !== [] && Schema::hasTable('productos_crediticios')) {
            $existentes = DB::table('productos_crediticios')->where('empresa_id', $this->contexto->idRequerido())->whereIn('uuid', $f->productos)->count();
            if ($existentes !== count(array_unique($f->productos))) {
                throw new ErrorComunicaciones('Algún producto de la audiencia no existe en la empresa.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function atributosActuales(ProgramacionRecordatorio $p): array
    {
        return [
            'nombre' => $p->nombre,
            'plantilla_clave' => $p->plantilla_clave,
            'canales' => $p->canales,
            'audiencia' => $p->audiencia,
            'periodicidad' => $p->periodicidad->value,
            'hora' => $p->hora,
            'dia_semana' => $p->dia_semana,
            'dia_mes' => $p->dia_mes,
            'ventana_inicio' => $p->ventana_inicio,
            'ventana_fin' => $p->ventana_fin,
            'limite_por_cliente_dia' => $p->limite_por_cliente_dia,
            'vigente_desde' => $p->vigente_desde->toDateString(),
            'vigente_hasta' => $p->vigente_hasta?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(ProgramacionRecordatorio $p): array
    {
        return [
            'nombre' => $p->nombre, 'plantilla_clave' => $p->plantilla_clave, 'canales' => $p->canales,
            'periodicidad' => $p->periodicidad->value, 'hora' => $p->hora, 'activa' => $p->activa,
        ];
    }

    private static function hora(string $valor): string
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $valor) !== 1) {
            throw new ErrorComunicaciones("Hora inválida: {$valor}");
        }

        return substr($valor, 0, 5).':00';
    }
}
