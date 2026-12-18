<?php

declare(strict_types=1);

namespace App\Nucleo\Temporadas;

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * ¿Qué temporada se vive hoy? (docs/temporadas.md)
 *
 * Fuente única de verdad: el frontend no calcula fechas, solo dibuja la
 * temporada que llega en la prop compartida `temporada` de Inertia.
 *
 * Orden de decisión:
 *  1. `temporadas.habilitadas` (config/env) apagado → nada, para todos.
 *  2. Vista previa de sesión (`?temporada=<clave>`) → esa, solo para quien la pidió.
 *  3. Empresa con `temporadas.habilitadas = false` → nada.
 *  4. `TEMPORADA_FORZADA` (plataforma) → esa.
 *  5. `temporadas.forzada` de la empresa → esa.
 *  6. Por fecha (zona de la empresa), sin las `temporadas.excluidas` de la empresa;
 *     en traslapes gana la prioridad mayor.
 *
 * Nunca lanza al calcular la temporada vigente: una decoración no tumba una pantalla.
 */
final class ServicioTemporadas
{
    public const CLAVE_SESION = 'temporada_vista_previa';

    public const CONF_HABILITADAS = 'temporadas.habilitadas';

    public const CONF_FORZADA = 'temporadas.forzada';

    public const CONF_EXCLUIDAS = 'temporadas.excluidas';

    /** @var array<int, array{habilitadas: bool, forzada: string|null, excluidas: list<string>, zona: string}> */
    private array $memo = [];

    public function __construct(private readonly ServicioConfiguracion $configuracion) {}

    /**
     * Prop compartida de Inertia para la solicitud actual (con vista previa de sesión).
     *
     * @return array{clave: string, nombre: string, desde: string, hasta: string, vista_previa: bool}|null
     */
    public function paraSolicitud(Request $request): ?array
    {
        try {
            $empresaId = $this->empresaDeSolicitud($request);
            $vistaPrevia = $this->vistaPreviaDeSolicitud($request, $empresaId);

            return $this->actual($empresaId, null, $vistaPrevia);
        } catch (Throwable $e) {
            Log::warning('ServicioTemporadas: no se pudo resolver la temporada de la solicitud', ['mensaje' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Temporada vigente lista para el frontend, o null.
     *
     * @return array{clave: string, nombre: string, desde: string, hasta: string, vista_previa: bool}|null
     */
    public function actual(?int $empresaId = null, ?CarbonInterface $fecha = null, ?Temporada $vistaPrevia = null): ?array
    {
        try {
            if (! $this->habilitadasEnPlataforma()) {
                return null;
            }

            $vigente = $vistaPrevia !== null
                ? $this->conRango($vistaPrevia, $this->dia($fecha, $empresaId))
                : $this->vigente($empresaId, $fecha);
        } catch (Throwable $e) {
            Log::warning('ServicioTemporadas: no se pudo calcular la temporada', ['mensaje' => $e->getMessage()]);

            return null;
        }

        if ($vigente === null) {
            return null;
        }

        return [
            'clave' => $vigente['temporada']->value,
            'nombre' => $vigente['temporada']->etiqueta(),
            'desde' => $vigente['desde']->toDateString(),
            'hasta' => $vigente['hasta']->toDateString(),
            'vista_previa' => $vistaPrevia !== null,
        ];
    }

    /**
     * @return array{temporada: Temporada, desde: CarbonImmutable, hasta: CarbonImmutable}|null
     */
    public function vigente(?int $empresaId = null, ?CarbonInterface $fecha = null): ?array
    {
        if (! $this->habilitadasEnPlataforma()) {
            return null;
        }

        $ajustes = $empresaId === null ? null : $this->ajustesEmpresa($empresaId);

        if ($ajustes !== null && ! $ajustes['habilitadas']) {
            return null;
        }

        $dia = $this->dia($fecha, $empresaId);
        $forzada = Temporada::tryFrom(trim((string) config('temporadas.forzada', '')))
            ?? Temporada::tryFrom((string) ($ajustes['forzada'] ?? ''));

        if ($forzada !== null) {
            return $this->conRango($forzada, $dia);
        }

        $excluidas = $ajustes['excluidas'] ?? [];
        $mejor = null;
        $mejorPrioridad = PHP_INT_MIN;

        foreach (Temporada::cases() as $temporada) {
            if (in_array($temporada->value, $excluidas, true)) {
                continue;
            }

            $rango = $this->rangoQueContiene($temporada, $dia);

            if ($rango === null) {
                continue;
            }

            $prioridad = (int) ($this->definicion($temporada)['prioridad'] ?? 0);

            if ($prioridad > $mejorPrioridad) {
                $mejor = ['temporada' => $temporada, 'desde' => $rango[0], 'hasta' => $rango[1]];
                $mejorPrioridad = $prioridad;
            }
        }

        return $mejor;
    }

    /**
     * Todas las temporadas con sus fechas (el rango que contiene la fecha o el de este año).
     *
     * @return list<array{clave: string, nombre: string, desde: string|null, hasta: string|null, prioridad: int, excluida: bool, activa: bool}>
     */
    public function catalogo(?int $empresaId = null, ?CarbonInterface $fecha = null): array
    {
        $dia = $this->dia($fecha, $empresaId);
        $vigente = $this->vigente($empresaId, $fecha);
        $excluidas = $empresaId === null ? [] : $this->ajustesEmpresa($empresaId)['excluidas'];
        $lista = [];

        foreach (Temporada::cases() as $temporada) {
            $rango = $this->rangoQueContiene($temporada, $dia) ?? $this->rango($temporada, $dia->year, $dia->timezoneName);
            $lista[] = [
                'clave' => $temporada->value,
                'nombre' => $temporada->etiqueta(),
                'desde' => $rango === null ? null : $rango[0]->toDateString(),
                'hasta' => $rango === null ? null : $rango[1]->toDateString(),
                'prioridad' => (int) ($this->definicion($temporada)['prioridad'] ?? 0),
                'excluida' => in_array($temporada->value, $excluidas, true),
                'activa' => $vigente !== null && $vigente['temporada'] === $temporada,
            ];
        }

        return $lista;
    }

    /**
     * Ajustes de temporada de la empresa (con valores por defecto).
     *
     * @return array{habilitadas: bool, forzada: string|null, excluidas: list<string>, zona: string}
     */
    public function ajustesEmpresa(int $empresaId): array
    {
        if (isset($this->memo[$empresaId])) {
            return $this->memo[$empresaId];
        }

        $forzada = $this->configuracion->obtener($empresaId, self::CONF_FORZADA);
        $excluidas = $this->configuracion->obtener($empresaId, self::CONF_EXCLUIDAS, []);
        $zona = DB::table('empresas')->where('id', $empresaId)->value('zona_horaria');

        return $this->memo[$empresaId] = [
            'habilitadas' => $this->configuracion->booleano($empresaId, self::CONF_HABILITADAS, true),
            'forzada' => is_string($forzada) && Temporada::tryFrom($forzada) !== null ? $forzada : null,
            'excluidas' => is_array($excluidas)
                ? array_values(array_filter($excluidas, static fn (mixed $c): bool => is_string($c) && Temporada::tryFrom($c) !== null))
                : [],
            'zona' => is_string($zona) && $zona !== '' ? $zona : $this->zonaPorDefecto(),
        ];
    }

    /**
     * Guarda los ajustes de la empresa (cada clave presente). Auditado por ServicioConfiguracion.
     *
     * @param  array{habilitadas?: bool, forzada?: string|null, excluidas?: list<string>}  $ajustes
     */
    public function configurar(int $empresaId, array $ajustes, ?int $usuarioId = null): void
    {
        if (array_key_exists('forzada', $ajustes) && $ajustes['forzada'] !== null && Temporada::tryFrom($ajustes['forzada']) === null) {
            throw new InvalidArgumentException('La temporada indicada no existe.');
        }

        foreach ($ajustes['excluidas'] ?? [] as $clave) {
            if (Temporada::tryFrom($clave) === null) {
                throw new InvalidArgumentException('Una de las temporadas excluidas no existe.');
            }
        }

        DB::transaction(function () use ($empresaId, $ajustes, $usuarioId): void {
            if (array_key_exists('habilitadas', $ajustes)) {
                $this->configuracion->establecer($empresaId, self::CONF_HABILITADAS, TipoConfiguracion::Booleano, $ajustes['habilitadas'], $usuarioId, 'Mostrar la decoración de temporada');
            }

            if (array_key_exists('forzada', $ajustes)) {
                $this->configuracion->establecer($empresaId, self::CONF_FORZADA, TipoConfiguracion::Texto, (string) ($ajustes['forzada'] ?? ''), $usuarioId, 'Temporada fijada por la empresa (vacío = por fecha)');
            }

            if (array_key_exists('excluidas', $ajustes)) {
                $this->configuracion->establecer($empresaId, self::CONF_EXCLUIDAS, TipoConfiguracion::Lista, array_values(array_unique($ajustes['excluidas'])), $usuarioId, 'Temporadas que la empresa no muestra');
            }
        });

        unset($this->memo[$empresaId]);
    }

    /**
     * Rango (inclusive) de la temporada que EMPIEZA en el año dado.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function rango(Temporada $temporada, int $anio, ?string $zona = null): ?array
    {
        $definicion = $this->definicion($temporada);
        $zona ??= $this->zonaPorDefecto();

        if ($definicion === null) {
            return null;
        }

        if (($definicion['regla'] ?? null) === 'tercer_domingo_junio') {
            $domingo = $this->tercerDomingoDeJunio($anio, $zona);

            return [
                $domingo->subDays(max(0, (int) ($definicion['dias_antes'] ?? 0))),
                $domingo->addDays(max(0, (int) ($definicion['dias_despues'] ?? 0))),
            ];
        }

        $desde = $this->mesDia($definicion['desde'] ?? null);
        $hasta = $this->mesDia($definicion['hasta'] ?? null);

        if ($desde === null || $hasta === null) {
            return null;
        }

        $cruzaAnio = $hasta[0] * 100 + $hasta[1] < $desde[0] * 100 + $desde[1];
        $inicio = CarbonImmutable::create($anio, $desde[0], $desde[1], 0, 0, 0, $zona);
        $fin = CarbonImmutable::create($cruzaAnio ? $anio + 1 : $anio, $hasta[0], $hasta[1], 0, 0, 0, $zona);

        return $inicio === null || $fin === null ? null : [$inicio, $fin];
    }

    public function tercerDomingoDeJunio(int $anio, ?string $zona = null): CarbonImmutable
    {
        $primero = CarbonImmutable::create($anio, 6, 1, 0, 0, 0, $zona ?? $this->zonaPorDefecto())
            ?? throw new InvalidArgumentException('Año inválido.');
        $primerDomingo = $primero->dayOfWeek === CarbonInterface::SUNDAY ? $primero : $primero->next(CarbonInterface::SUNDAY);

        return $primerDomingo->addWeeks(2);
    }

    private function habilitadasEnPlataforma(): bool
    {
        return (bool) config('temporadas.habilitadas', true);
    }

    /**
     * @return array{temporada: Temporada, desde: CarbonImmutable, hasta: CarbonImmutable}
     */
    private function conRango(Temporada $temporada, CarbonImmutable $dia): array
    {
        $rango = $this->rangoQueContiene($temporada, $dia) ?? $this->rango($temporada, $dia->year, $dia->timezoneName) ?? [$dia, $dia];

        return ['temporada' => $temporada, 'desde' => $rango[0], 'hasta' => $rango[1]];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function rangoQueContiene(Temporada $temporada, CarbonImmutable $dia): ?array
    {
        // El año anterior cubre los rangos que cruzan el 31 de diciembre.
        foreach ([$dia->year - 1, $dia->year] as $anio) {
            $rango = $this->rango($temporada, $anio, $dia->timezoneName);

            if ($rango !== null && $dia->betweenIncluded($rango[0], $rango[1])) {
                return $rango;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function definicion(Temporada $temporada): ?array
    {
        $definicion = config('temporadas.temporadas.'.$temporada->value);

        return is_array($definicion) ? $definicion : null;
    }

    /**
     * «MM-DD» → [mes, día]. El 29 de febrero no se admite (no existe todos los años).
     *
     * @return array{0: int, 1: int}|null
     */
    private function mesDia(mixed $valor): ?array
    {
        if (! is_string($valor) || preg_match('/^(\d{2})-(\d{2})$/', $valor, $partes) !== 1) {
            return null;
        }

        $mes = (int) $partes[1];
        $dia = (int) $partes[2];

        return checkdate($mes, $dia, 2001) ? [$mes, $dia] : null;
    }

    private function dia(?CarbonInterface $fecha, ?int $empresaId): CarbonImmutable
    {
        $zona = $empresaId === null ? $this->zonaPorDefecto() : $this->ajustesEmpresa($empresaId)['zona'];
        $base = $fecha === null ? CarbonImmutable::now() : CarbonImmutable::instance($fecha);

        return $base->setTimezone($zona)->startOfDay();
    }

    private function zonaPorDefecto(): string
    {
        $zona = config('temporadas.zona_horaria');

        return is_string($zona) && $zona !== '' ? $zona : 'America/Mexico_City';
    }

    private function empresaDeSolicitud(Request $request): ?int
    {
        if ($request->user() === null) {
            return null;
        }

        $contexto = app(ContextoEmpresa::class);

        if ($contexto->tiene() && ! $contexto->esSistema()) {
            return $contexto->id();
        }

        $enSesion = $request->hasSession() ? $request->session()->get(EstablecerContextoEmpresa::CLAVE_SESION) : null;

        return is_numeric($enSesion) ? (int) $enSesion : null;
    }

    /**
     * `?temporada=<clave>` guarda la vista previa en la sesión; `?temporada=real` la quita.
     * Solo en ambientes de desarrollo o con el permiso organizacion.temporada.configurar.
     */
    private function vistaPreviaDeSolicitud(Request $request, ?int $empresaId): ?Temporada
    {
        if (! $request->hasSession()) {
            return null;
        }

        $sesion = $request->session();
        $pedida = $request->query('temporada');

        if (is_string($pedida) && $pedida !== '') {
            if ($pedida === 'real') {
                $sesion->forget(self::CLAVE_SESION);
            } elseif (Temporada::tryFrom($pedida) !== null && $this->puedeVistaPrevia($request, $empresaId)) {
                $sesion->put(self::CLAVE_SESION, $pedida);
            }
        }

        $guardada = $sesion->get(self::CLAVE_SESION);

        return is_string($guardada) ? Temporada::tryFrom($guardada) : null;
    }

    private function puedeVistaPrevia(Request $request, ?int $empresaId): bool
    {
        $libres = config('temporadas.vista_previa_libre_en', []);
        $libres = is_array($libres) ? array_values(array_filter($libres, 'is_string')) : [];

        if ($libres !== [] && in_array(app()->environment(), $libres, true)) {
            return true;
        }

        $usuario = $request->user();

        if (! $usuario instanceof User || $empresaId === null) {
            return false;
        }

        return in_array('organizacion.temporada.configurar', app(AutorizadorCoreLana::class)->permisosEfectivos($usuario, $empresaId), true);
    }
}
