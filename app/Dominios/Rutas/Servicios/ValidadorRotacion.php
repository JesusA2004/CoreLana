<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Modelos\MovimientoPlanRotacion;
use App\Dominios\Rutas\Modelos\PlanRotacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use Illuminate\Support\Facades\DB;

/**
 * Valida un plan de rotación y calcula el orden de ejecución.
 *
 * Grafo de dependencias: el movimiento M (ruta R, entra E) DEPENDE del movimiento M' en el que E sale
 * de su ruta actual R' (R' debe liberarse antes). Cada movimiento tiene a lo más una dependencia, así
 * que el grafo es funcional: sus componentes son CADENAS (A→B→C) o CICLOS (A→B→C→A, intercambios).
 * Los ciclos se ejecutan gracias a la restricción diferible rutas_titular_una_ruta (sin titular temporal).
 *
 * Errores (bloquean): ruta inexistente/inactiva, titular actual ≠ saliente declarado, entrante es
 * suplente de la ruta, gestor que entra a 2 rutas cuando la política es una ruta por gestor, ruta sin
 * entrante sin permite_sin_asignar, gestor con jornada abierta o caja abierta (debe cerrarlas).
 * Advertencias: rutas sin asignar (permitidas), gestores que quedan sin ruta, entrante que conserva
 * otra ruta (si la política permite varias).
 */
final class ValidadorRotacion
{
    public function __construct(private readonly ConfiguracionRutas $config) {}

    /**
     * @return array{valido: bool, orden: list<array{orden: int, ruta_uuid: string, ruta_clave: string, saliente_uuid: string|null, entrante_uuid: string|null, depende_de_ruta_uuid: string|null}>, cadenas: list<list<string>>, ciclos: list<list<string>>, errores: list<array<string, mixed>>, advertencias: list<array<string, mixed>>}
     */
    public function validar(PlanRotacionRuta $plan): array
    {
        /** @var list<MovimientoPlanRotacion> $movs */
        $movs = array_values($plan->movimientos()->orderBy('id')->get()->all());
        $rutas = Ruta::query()->whereIn('id', array_map(fn ($m) => $m->ruta_id, $movs))->get()->keyBy('id');
        $usuarios = array_values(array_unique(array_filter(array_merge(
            array_map(fn ($m) => $m->gestor_saliente_id, $movs),
            array_map(fn ($m) => $m->gestor_entrante_id, $movs),
        ))));
        $uuids = DB::table('users')->whereIn('id', $usuarios === [] ? [0] : $usuarios)->pluck('uuid', 'id')->map(fn ($v) => (string) $v)->all();
        $u = fn (?int $id) => $id === null ? null : ($uuids[$id] ?? null);
        $unaRuta = $this->config->booleano($plan->empresa_id, 'rutas.gestor_una_ruta');
        $errores = [];
        $advertencias = [];

        // 1. Validaciones por movimiento.
        $entradas = [];

        foreach ($movs as $m) {
            $ruta = $rutas->get($m->ruta_id);

            if (! $ruta instanceof Ruta || $ruta->estado !== EstadoRuta::Activa) {
                $errores[] = ['codigo' => 'ruta_inactiva', 'ruta_uuid' => $ruta instanceof Ruta ? $ruta->uuid : null];

                continue;
            }

            if ($ruta->gestor_titular_id !== $m->gestor_saliente_id) {
                $errores[] = ['codigo' => 'titular_cambio', 'ruta_uuid' => $ruta->uuid, 'esperado_uuid' => $u($m->gestor_saliente_id), 'actual_uuid' => $u($ruta->gestor_titular_id)];
            }

            if ($m->gestor_entrante_id === null) {
                $plan->permite_sin_asignar
                    ? $advertencias[] = ['codigo' => 'ruta_sin_asignar', 'ruta_uuid' => $ruta->uuid]
                    : $errores[] = ['codigo' => 'ruta_sin_asignar_no_permitida', 'ruta_uuid' => $ruta->uuid];
            } else {
                $entradas[$m->gestor_entrante_id][] = $ruta->uuid;

                if ($ruta->gestor_suplente_id === $m->gestor_entrante_id) {
                    $errores[] = ['codigo' => 'entrante_es_suplente', 'ruta_uuid' => $ruta->uuid, 'gestor_uuid' => $u($m->gestor_entrante_id)];
                }
            }
        }

        foreach ($entradas as $gestorId => $rutasEntrada) {
            if ($unaRuta && count($rutasEntrada) > 1) {
                $errores[] = ['codigo' => 'gestor_en_varias_rutas', 'gestor_uuid' => $u($gestorId), 'rutas' => $rutasEntrada];
            }
        }

        // 2. Bloqueos operativos: jornada abierta o caja abierta de cualquier gestor involucrado.
        foreach (DB::table('jornadas_campo')->where('empresa_id', $plan->empresa_id)->whereIn('usuario_id', $usuarios === [] ? [0] : $usuarios)
            ->where('estado', 'abierta')->pluck('usuario_id')->unique() as $id) {
            $errores[] = ['codigo' => 'jornada_abierta', 'gestor_uuid' => $u((int) $id)];
        }

        foreach (DB::table('sesiones_caja')->where('empresa_id', $plan->empresa_id)->whereIn('usuario_id', $usuarios === [] ? [0] : $usuarios)
            ->whereNotIn('estado', ['cerrada', 'cancelada'])->pluck('usuario_id')->unique() as $id) {
            $errores[] = ['codigo' => 'caja_abierta', 'gestor_uuid' => $u((int) $id)];
        }

        // 3. Grafo funcional y orden (dependencias primero).
        $salePor = [];

        foreach ($movs as $i => $m) {
            if ($m->gestor_saliente_id !== null) {
                $salePor[$m->gestor_saliente_id] = $i;
            }
        }

        $depende = [];

        foreach ($movs as $i => $m) {
            $j = $m->gestor_entrante_id === null ? null : ($salePor[$m->gestor_entrante_id] ?? null);
            $depende[$i] = $j !== null && $j !== $i ? $j : null;
        }

        // Recorrido iterativo del grafo funcional: cada camino se recorre hasta un nodo ya ordenado,
        // hasta el final de la cadena o hasta cerrar un ciclo; se ordena de la dependencia hacia atrás.
        /** @var array<int, true> $hecho */
        $hecho = [];
        /** @var array<int, true> $enCiclo */
        $enCiclo = [];
        /** @var list<int> $orden */
        $orden = [];
        /** @var list<list<string>> $ciclos */
        $ciclos = [];
        $clave = fn (int $i): string => (string) ($rutas->get($movs[$i]->ruta_id)->clave ?? $movs[$i]->ruta_id);

        foreach (array_keys($movs) as $inicio) {
            /** @var list<int> $camino */
            $camino = [];
            $posicion = [];

            for ($k = $inicio; $k !== null && ! isset($hecho[$k]); $k = $depende[$k]) {
                if (isset($posicion[$k])) {
                    $ciclo = array_slice($camino, $posicion[$k]);

                    foreach ($ciclo as $c) {
                        $enCiclo[$c] = true;
                    }

                    $ciclos[] = array_map($clave, $ciclo);

                    break;
                }

                $posicion[$k] = count($camino);
                $camino[] = $k;
            }

            foreach (array_reverse($camino) as $k) {
                $hecho[$k] = true;
                $orden[] = $k;
            }
        }

        // Cadenas: desde cada movimiento del que nadie depende, siguiendo dependencias (fuera de ciclos).
        $dependientes = array_count_values(array_filter($depende, fn ($v) => $v !== null));
        $cadenas = [];

        foreach (array_keys($movs) as $i) {
            if (isset($dependientes[$i]) || isset($enCiclo[$i]) || $depende[$i] === null) {
                continue;
            }

            $cadena = [$clave($i)];

            for ($k = $depende[$i]; $k !== null && ! isset($enCiclo[$k]); $k = $depende[$k]) {
                $cadena[] = $clave($k);
            }

            $cadenas[] = $cadena;
        }

        // 4. Gestores que quedan sin ruta tras el plan.
        $saliendo = array_filter(array_map(fn ($m) => $m->gestor_saliente_id, $movs));
        $rutasPlan = array_map(fn ($m) => $m->ruta_id, $movs);

        foreach (array_unique($saliendo) as $gestorId) {
            $conserva = Ruta::query()->where('gestor_titular_id', $gestorId)->whereNotIn('id', $rutasPlan)->exists();

            if (! isset($entradas[$gestorId]) && ! $conserva) {
                $advertencias[] = ['codigo' => 'gestor_sin_ruta', 'gestor_uuid' => $u($gestorId)];
            }
        }

        if (! $unaRuta) {
            foreach (array_keys($entradas) as $gestorId) {
                if (! in_array($gestorId, $saliendo, true) && Ruta::query()->where('gestor_titular_id', $gestorId)->whereNotIn('id', $rutasPlan)->exists()) {
                    $advertencias[] = ['codigo' => 'gestor_con_varias_rutas', 'gestor_uuid' => $u($gestorId)];
                }
            }
        }

        $resultado = [];

        foreach ($orden as $n => $i) {
            $m = $movs[$i];
            $resultado[] = [
                'orden' => $n + 1,
                'ruta_uuid' => (string) $rutas->get($m->ruta_id)?->uuid,
                'ruta_clave' => $clave($i),
                'saliente_uuid' => $u($m->gestor_saliente_id),
                'entrante_uuid' => $u($m->gestor_entrante_id),
                'depende_de_ruta_uuid' => $depende[$i] === null ? null : (string) $rutas->get($movs[$depende[$i]]->ruta_id)?->uuid,
            ];
        }

        return [
            'valido' => $errores === [],
            'orden' => $resultado,
            'cadenas' => $cadenas,
            'ciclos' => $ciclos,
            'errores' => $errores,
            'advertencias' => $advertencias,
        ];
    }

    /**
     * Persiste el orden calculado en los movimientos.
     *
     * @param  array{orden: list<array{orden: int, ruta_uuid: string}>}  $resultado
     */
    public function guardarOrden(PlanRotacionRuta $plan, array $resultado): void
    {
        $porRuta = [];

        foreach ($resultado['orden'] as $fila) {
            $porRuta[$fila['ruta_uuid']] = $fila['orden'];
        }

        foreach ($plan->movimientos()->get() as $m) {
            $uuid = (string) DB::table('rutas')->where('id', $m->ruta_id)->value('uuid');
            $m->orden = $porRuta[$uuid] ?? null;
            $m->save();
        }
    }
}
