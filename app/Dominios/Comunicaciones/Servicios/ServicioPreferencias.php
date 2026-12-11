<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\HorarioSilencio;
use App\Dominios\Comunicaciones\Modelos\PreferenciaNotificacion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Preferencias por usuario (categoría × canal; sin fila = habilitado) y horario de
 * silencio (personal o, en su defecto, el de la empresa), evaluado en la zona horaria
 * de la empresa.
 */
final class ServicioPreferencias
{
    public function __construct(private readonly ConfiguracionComunicaciones $configuracion) {}

    public function habilitado(int $usuarioId, CategoriaNotificacion $categoria, CanalNotificacion $canal): bool
    {
        if ($categoria->esObligatoria()) {
            return true;
        }

        $valor = PreferenciaNotificacion::query()
            ->where('usuario_id', $usuarioId)
            ->where('categoria', $categoria->value)
            ->where('canal', $canal->value)
            ->value('habilitado');

        return $valor === null || (bool) $valor;
    }

    /**
     * @return array{preferencias: list<array{categoria: string, canal: string, habilitado: bool, obligatoria: bool}>, silencio: array{inicio: string, fin: string}|null, silencio_empresa: array{inicio: string, fin: string}|null, zona_horaria: string}
     */
    public function listar(int $empresaId, int $usuarioId): array
    {
        $filas = PreferenciaNotificacion::query()->where('usuario_id', $usuarioId)->get()
            ->keyBy(fn (PreferenciaNotificacion $p) => $p->categoria.'|'.$p->canal);

        $preferencias = [];
        foreach (CategoriaNotificacion::cases() as $categoria) {
            foreach (CanalNotificacion::cases() as $canal) {
                $fila = $filas->get($categoria->value.'|'.$canal->value);
                $preferencias[] = [
                    'categoria' => $categoria->value,
                    'canal' => $canal->value,
                    'habilitado' => $categoria->esObligatoria() || $fila === null || $fila->habilitado,
                    'obligatoria' => $categoria->esObligatoria(),
                ];
            }
        }

        return [
            'preferencias' => $preferencias,
            'silencio' => $this->silencioUsuario($usuarioId),
            'silencio_empresa' => $this->configuracion->silencioEmpresa($empresaId),
            'zona_horaria' => $this->configuracion->zonaHoraria($empresaId),
        ];
    }

    /**
     * @param  list<array{categoria: string, canal: string, habilitado: bool}>  $cambios
     * @param  array{inicio: string, fin: string}|false|null  $silencio  false = no tocar; null = quitar
     */
    public function actualizar(int $usuarioId, array $cambios, array|false|null $silencio = false): void
    {
        foreach ($cambios as $cambio) {
            $categoria = CategoriaNotificacion::from($cambio['categoria']);
            if ($categoria->esObligatoria() && ! $cambio['habilitado']) {
                throw new ErrorComunicaciones("La categoría {$categoria->value} es obligatoria y no puede desactivarse.");
            }
        }

        DB::transaction(function () use ($usuarioId, $cambios, $silencio): void {
            foreach ($cambios as $cambio) {
                PreferenciaNotificacion::query()->updateOrCreate(
                    ['usuario_id' => $usuarioId, 'categoria' => $cambio['categoria'], 'canal' => $cambio['canal']],
                    ['habilitado' => $cambio['habilitado']],
                );
            }

            if ($silencio === null) {
                HorarioSilencio::query()->where('usuario_id', $usuarioId)->delete();
            } elseif (is_array($silencio)) {
                if ($silencio['inicio'] === $silencio['fin']) {
                    throw new ErrorComunicaciones('El horario de silencio debe tener inicio y fin distintos.');
                }
                HorarioSilencio::query()->updateOrCreate(['usuario_id' => $usuarioId], ['inicio' => $silencio['inicio'], 'fin' => $silencio['fin']]);
            }
        });
    }

    /**
     * @return array{inicio: string, fin: string}|null
     */
    public function silencioUsuario(int $usuarioId): ?array
    {
        $fila = HorarioSilencio::query()->where('usuario_id', $usuarioId)->first();

        return $fila === null ? null : ['inicio' => substr($fila->inicio, 0, 5), 'fin' => substr($fila->fin, 0, 5)];
    }

    /**
     * Si $ahora cae en el horario de silencio, devuelve el instante (UTC) en que termina.
     */
    public function diferirHasta(int $empresaId, ?int $usuarioId, CarbonImmutable $ahora): ?CarbonImmutable
    {
        $silencio = ($usuarioId !== null ? $this->silencioUsuario($usuarioId) : null) ?? $this->configuracion->silencioEmpresa($empresaId);
        if ($silencio === null) {
            return null;
        }

        return self::finSilencio($silencio['inicio'], $silencio['fin'], $ahora->setTimezone($this->configuracion->zonaHoraria($empresaId)));
    }

    /**
     * @param  CarbonImmutable  $local  instante en la zona horaria de la empresa
     */
    public static function finSilencio(string $inicio, string $fin, CarbonImmutable $local): ?CarbonImmutable
    {
        $minutos = fn (string $hhmm): int => ((int) substr($hhmm, 0, 2)) * 60 + (int) substr($hhmm, 3, 2);
        $i = $minutos($inicio);
        $f = $minutos($fin);
        $t = $local->hour * 60 + $local->minute;
        $finHoy = $local->startOfDay()->addMinutes($f);

        if ($i < $f) {
            return $t >= $i && $t < $f ? $finHoy->utc() : null;
        }

        // Cruza medianoche (p. ej. 21:00–08:00).
        if ($t >= $i) {
            return $local->startOfDay()->addDay()->addMinutes($f)->utc();
        }

        return $t < $f ? $finHoy->utc() : null;
    }
}
