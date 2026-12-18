<?php

/*
| Apoyo de las pruebas de Revisiones (require_once).
|  - revEntregarOutbox(): entrega los eventos outbox pendientes al escucha de la bandeja (como el relevo).
|  - FuentePruebaRevision: fuente en memoria (por empresa) para probar la bandeja sin otro dominio.
*/

use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Dominios\Revisiones\Escuchas\IndexarCasosDesdeOutbox;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (! function_exists('revEntregarOutbox')) {
    /** Entrega TODOS los eventos outbox al escucha de la bandeja (idempotente: puede llamarse varias veces). */
    function revEntregarOutbox(): void
    {
        $contexto = app(ContextoEmpresa::class);
        $actual = $contexto->id();
        $escucha = app(IndexarCasosDesdeOutbox::class);
        foreach (DB::table('eventos_outbox')->orderBy('id')->get() as $e) {
            $evento = new EventoOutbox((string) $e->uuid, $e->empresa_id !== null ? (int) $e->empresa_id : null, (string) $e->tipo,
                (string) $e->agregado_tipo, (int) $e->agregado_id, (array) json_decode((string) $e->carga, true), null);
            if ($evento->empresaId !== null) {
                $contexto->ejecutarEn($evento->empresaId, fn () => $escucha->handle($evento));
            }
        }
        if ($actual !== null) {
            $contexto->establecer($actual);
        }
    }

    /** Registra un pendiente en la fuente de prueba y emite su evento outbox. */
    function revPendiente(int $empresaId, ?int $sucursalId, ?User $generador, string $monto = '100.00', int $horasAtras = 0): string
    {
        $uuid = (string) Str::uuid7();
        FuentePruebaRevision::$registros[$uuid] = [
            'empresa_id' => $empresaId, 'sucursal_id' => $sucursalId, 'generado_por' => $generador?->id, 'monto' => $monto,
            'pendiente' => true, 'ocurrido_en' => CarbonImmutable::now()->subHours($horasAtras)->toIso8601String(), 'atenciones' => 0,
        ];

        return $uuid;
    }
}

if (! class_exists('FuentePruebaRevision')) {
    /** Fuente en memoria: el "dominio dueño" de prueba. `atender` cierra el pendiente; `anotar` no. */
    final class FuentePruebaRevision implements FuenteCasosRevision
    {
        /** @var array<string, array<string, mixed>> */
        public static array $registros = [];

        public function tipo(): string
        {
            return 'prueba.pendiente';
        }

        public function descripcion(): string
        {
            return 'Pendiente de prueba';
        }

        public function slaHorasPorOmision(): int
        {
            return 2;
        }

        public function eventos(): array
        {
            return ['prueba.pendiente_registrado'];
        }

        public function fuenteDesdeEvento(EventoOutbox $evento): ?string
        {
            return is_string($evento->carga['uuid'] ?? null) ? $evento->carga['uuid'] : null;
        }

        public function pendientes(FiltroCasosFuente $filtro): iterable
        {
            foreach (array_keys(self::$registros) as $uuid) {
                $foto = $this->caso($uuid);
                if ($foto !== null && $foto->pendiente) {
                    yield $foto;
                }
            }
        }

        public function caso(string $fuenteUuid): ?CasoFuente
        {
            $r = self::$registros[$fuenteUuid] ?? null;
            if ($r === null || $r['empresa_id'] !== app(ContextoEmpresa::class)->idRequerido()) {
                return null;
            }

            return new CasoFuente('prueba.pendiente', $fuenteUuid, (bool) $r['pendiente'], $r['sucursal_id'], null, Decimal::monto((string) $r['monto']),
                $r['generado_por'], CarbonImmutable::parse((string) $r['ocurrido_en']), 'prueba', 'Pendiente de prueba por '.$r['monto']);
        }

        public function detalle(string $fuenteUuid): array
        {
            return ['uuid' => $fuenteUuid, 'atenciones' => self::$registros[$fuenteUuid]['atenciones'] ?? 0];
        }

        public function acciones(CasoFuente $caso): array
        {
            return [
                new AccionCaso('atender', 'Atender', ['nota' => ['required', 'string', 'min:3']]),
                new AccionCaso('anotar', 'Anotar sin cerrar', [], false),
            ];
        }

        public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
        {
            self::$registros[$caso->fuenteUuid]['atenciones']++;
            if ($accion === 'atender') {
                self::$registros[$caso->fuenteUuid]['pendiente'] = false;
            }

            return new ResultadoResolucion($accion === 'atender' ? 'atendido' : 'pendiente');
        }
    }
}
