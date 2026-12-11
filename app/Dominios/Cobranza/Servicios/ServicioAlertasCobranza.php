<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\TipoAlertaCobranza;
use App\Dominios\Cobranza\Modelos\AlertaCobranza;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alertas de cobranza. Cada alerta es un renglón inmutable con `clave_unica` por empresa: el mismo hecho
 * (promesa X incumplida, crédito Y que entra al tramo >60 en su episodio de atraso Z, resumen del día D de la
 * sucursal S) produce una sola alerta aunque el proceso corra varias veces o en varios servidores.
 * La entrega (push + bandeja) la hace la escucha NotificarAlertasCobranza a partir del outbox
 * `cobranza.alerta_generada`.
 */
final class ServicioAlertasCobranza
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Outbox $outbox,
        private readonly DestinatariosCobranza $destinatarios,
        private readonly ConfiguracionCobranza $config,
        private readonly FechaNegocio $fechas,
    ) {}

    /**
     * Registra la alerta si no existía (devuelve null si ya existía). Debe llamarse dentro de una transacción
     * o abre la suya.
     *
     * @param  array<string, mixed>  $datos  sin PII
     * @param  list<int>|null  $destinatarios  ids de usuario; null = gestor(es) del crédito + supervisores
     */
    public function registrar(
        TipoAlertaCobranza $tipo,
        string $claveUnica,
        string $descripcion,
        ?int $creditoId = null,
        ?int $gestorId = null,
        ?int $sucursalId = null,
        ?int $umbral = null,
        array $datos = [],
        ?array $destinatarios = null,
    ): ?AlertaCobranza {
        $empresaId = $this->contexto->idRequerido();

        return DB::transaction(function () use ($empresaId, $tipo, $claveUnica, $descripcion, $creditoId, $gestorId, $sucursalId, $umbral, $datos, $destinatarios): ?AlertaCobranza {
            if ($destinatarios === null) {
                $gestores = $creditoId !== null ? $this->destinatarios->gestoresDe($creditoId) : ($gestorId !== null ? [$gestorId] : []);
                $supervisores = $sucursalId !== null ? $this->destinatarios->supervisoresDe($empresaId, $sucursalId, $gestores) : [];
                $destinatarios = array_values(array_unique([...$gestores, ...$supervisores]));
            }
            $uuids = DestinatariosCobranza::uuids($destinatarios);
            $uuid = (string) Str::uuid7();

            $insertadas = DB::table('alertas_cobranza')->insertOrIgnore([
                'uuid' => $uuid,
                'empresa_id' => $empresaId,
                'tipo' => $tipo->value,
                'clave_unica' => mb_substr($claveUnica, 0, 200),
                'credito_id' => $creditoId,
                'gestor_id' => $gestorId,
                'sucursal_id' => $sucursalId,
                'umbral_dias' => $umbral,
                'descripcion' => mb_substr($descripcion, 0, 500),
                'datos' => json_encode($datos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'destinatarios' => json_encode($uuids, JSON_THROW_ON_ERROR),
                'fecha_negocio' => $this->fechas->hoy()->toDateString(),
                'generada_en' => CarbonImmutable::now(),
            ]);
            if ($insertadas === 0) {
                return null;
            }

            /** @var AlertaCobranza $alerta */
            $alerta = AlertaCobranza::query()->where('uuid', $uuid)->firstOrFail();
            $this->outbox->registrar('cobranza.alerta_generada', 'alerta_cobranza', $alerta->id, [
                'version' => 1,
                'alerta_uuid' => $alerta->uuid,
                'tipo' => $tipo->value,
                'descripcion' => $alerta->descripcion,
                'credito_uuid' => $creditoId !== null ? (string) DB::table('creditos')->where('id', $creditoId)->value('uuid') : null,
                'gestor_uuid' => $gestorId !== null ? (string) DB::table('users')->where('id', $gestorId)->value('uuid') : null,
                'sucursal_uuid' => $sucursalId !== null ? (string) DB::table('sucursales')->where('id', $sucursalId)->value('uuid') : null,
                'umbral_dias' => $umbral,
                'datos' => $datos,
                'destinatarios_usuarios_uuids' => $uuids,
            ]);

            return $alerta;
        });
    }

    /**
     * Créditos activos que entraron a un tramo de mora (>30, >60, >90 días por omisión; configurable).
     * dias_vencido = hoy − vencimiento de la cuota vigente impaga más antigua (misma fórmula que
     * Créditos\MetricasDias). Una alerta por (crédito, umbral, episodio de atraso = cuota más antigua impaga);
     * si cruza varios umbrales a la vez se registran todos pero solo el mayor notifica.
     *
     * @return int alertas nuevas notificadas
     */
    public function alertarTramosMora(?CarbonImmutable $hoy = null): int
    {
        $umbrales = $this->config->enteros('cobranza.alertas.umbrales_tramo');
        if ($umbrales === []) {
            return 0;
        }
        $hoy ??= $this->fechas->hoy();
        $empresaId = $this->contexto->idRequerido();
        $minimo = min($umbrales);
        $nuevas = 0;

        $filas = DB::select(
            'SELECT c.id AS credito_id, c.uuid, c.numero_contrato, c.sucursal_id, x.cuota_id, x.fecha_vencimiento,
                    (?::date - x.fecha_vencimiento) AS dias
               FROM creditos c
               JOIN LATERAL (
                    SELECT cu.id AS cuota_id, cu.fecha_vencimiento
                      FROM cuotas cu
                     WHERE cu.credito_id = c.id AND cu.vigente AND cu.fecha_vencimiento < ?::date
                       AND EXISTS (SELECT 1 FROM conceptos_cuota cc WHERE cc.cuota_id = cu.id AND cc.saldo > 0)
                     ORDER BY cu.fecha_vencimiento, cu.numero LIMIT 1
               ) x ON true
              WHERE c.empresa_id = ? AND c.estado IN (?, ?) AND (?::date - x.fecha_vencimiento) > ?
              ORDER BY c.id',
            [$hoy->toDateString(), $hoy->toDateString(), $empresaId, EstadoCredito::Vigente->value, EstadoCredito::Vencido->value, $hoy->toDateString(), $minimo]
        );

        foreach ($filas as $f) {
            $dias = (int) $f->dias;
            $cruzados = array_values(array_filter($umbrales, fn (int $u) => $dias > $u));
            DB::transaction(function () use ($f, $dias, $cruzados, &$nuevas): void {
                $mayorNuevo = null;
                foreach ($cruzados as $u) {
                    $clave = "tramo:{$f->credito_id}:{$u}:{$f->cuota_id}";
                    $existe = DB::table('alertas_cobranza')->where('empresa_id', $this->contexto->idRequerido())->where('clave_unica', $clave)->exists();
                    if (! $existe) {
                        $mayorNuevo = $u;
                    }
                }
                if ($mayorNuevo === null) {
                    return;
                }
                // Los umbrales menores no notificados se registran para no volver a evaluarlos.
                foreach ($cruzados as $u) {
                    if ($u === $mayorNuevo) {
                        continue;
                    }
                    DB::table('alertas_cobranza')->insertOrIgnore([
                        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->contexto->idRequerido(), 'tipo' => TipoAlertaCobranza::TramoMora->value,
                        'clave_unica' => "tramo:{$f->credito_id}:{$u}:{$f->cuota_id}", 'credito_id' => (int) $f->credito_id, 'sucursal_id' => (int) $f->sucursal_id,
                        'umbral_dias' => $u, 'descripcion' => "Crédito {$f->numero_contrato} con más de {$u} días de atraso (superado por un tramo mayor)",
                        'datos' => json_encode(['dias_vencido' => $dias, 'notificada' => false], JSON_THROW_ON_ERROR), 'destinatarios' => '[]',
                        'fecha_negocio' => $this->fechas->hoy()->toDateString(), 'generada_en' => CarbonImmutable::now(),
                    ]);
                }
                $alerta = $this->registrar(
                    TipoAlertaCobranza::TramoMora,
                    "tramo:{$f->credito_id}:{$mayorNuevo}:{$f->cuota_id}",
                    "Crédito {$f->numero_contrato} entró al tramo de más de {$mayorNuevo} días de atraso ({$dias} días)",
                    (int) $f->credito_id,
                    null,
                    (int) $f->sucursal_id,
                    $mayorNuevo,
                    ['dias_vencido' => $dias, 'numero_contrato' => (string) $f->numero_contrato, 'cuota_mas_antigua_vencimiento' => (string) $f->fecha_vencimiento],
                );
                if ($alerta !== null) {
                    $nuevas++;
                }
            });
        }

        return $nuevas;
    }

    /**
     * Resumen diario al supervisor: gestores con cartera titular exigible hoy (vencido o que vence hoy) y CERO
     * gestiones registradas en la fecha de negocio. Una alerta por sucursal y día (solo si hay alguno).
     *
     * @return int alertas nuevas
     */
    public function resumenSinGestiones(?CarbonImmutable $hoy = null): int
    {
        $hoy ??= $this->fechas->hoy();
        $empresaId = $this->contexto->idRequerido();
        $zona = (string) (DB::table('empresas')->where('id', $empresaId)->value('zona_horaria') ?: config('app.timezone'));
        $inicio = CarbonImmutable::parse($hoy->toDateString(), $zona)->startOfDay();
        $fin = $inicio->addDay();

        $filas = DB::select(
            "SELECT c.sucursal_id, a.usuario_id, u.name, COUNT(DISTINCT c.id) AS creditos
               FROM asignaciones_cartera a
               JOIN creditos c ON c.id = a.credito_id
               JOIN users u ON u.id = a.usuario_id
              WHERE a.empresa_id = ? AND a.rol = 'titular' AND a.vigente_hasta IS NULL AND c.estado IN (?, ?)
                AND EXISTS (SELECT 1 FROM cuotas cu JOIN conceptos_cuota cc ON cc.cuota_id = cu.id
                             WHERE cu.credito_id = c.id AND cu.vigente AND cu.fecha_vencimiento <= ?::date AND cc.saldo > 0)
                AND NOT EXISTS (SELECT 1 FROM gestiones_cobranza g WHERE g.empresa_id = a.empresa_id AND g.gestor_id = a.usuario_id
                                 AND g.fecha_gestion >= ? AND g.fecha_gestion < ?)
              GROUP BY c.sucursal_id, a.usuario_id, u.name
              ORDER BY c.sucursal_id, a.usuario_id",
            [$empresaId, EstadoCredito::Vigente->value, EstadoCredito::Vencido->value, $hoy->toDateString(), $inicio->toIso8601String(), $fin->toIso8601String()]
        );

        $porSucursal = [];
        foreach ($filas as $f) {
            $porSucursal[(int) $f->sucursal_id][] = $f;
        }
        $nuevas = 0;
        foreach ($porSucursal as $sucursalId => $gestores) {
            $nombres = array_map(fn ($g) => (string) $g->name, $gestores);
            $alerta = $this->registrar(
                TipoAlertaCobranza::SinGestiones,
                "sin_gestiones:{$sucursalId}:{$hoy->toDateString()}",
                count($gestores).' gestor(es) sin gestiones hoy: '.implode(', ', $nombres),
                null,
                null,
                $sucursalId,
                null,
                ['fecha' => $hoy->toDateString(), 'gestores' => array_map(fn ($g) => ['gestor_uuid' => (string) DB::table('users')->where('id', $g->usuario_id)->value('uuid'), 'creditos_exigibles' => (int) $g->creditos], $gestores)],
                $this->destinatarios->supervisoresDe($empresaId, $sucursalId),
            );
            $nuevas += $alerta !== null ? 1 : 0;
        }

        return $nuevas;
    }
}
