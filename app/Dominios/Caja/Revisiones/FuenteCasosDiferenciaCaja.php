<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Revisiones;

use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioDiferenciasCaja;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — diferencias de caja (apertura, arqueo, cierre y RECEPCIÓN de entregas) sin autorizar.
 *
 * Acciones = ServicioDiferenciasCaja: `justificar` (caja.diferencia.justificar; el caso sigue abierto) y
 * `autorizar` (caja.diferencia.autorizar por monto; contabiliza la diferencia y cierra el caso). Segregación del
 * dueño: ni el responsable (cajero) ni quien la registró pueden autorizarla.
 */
final class FuenteCasosDiferenciaCaja implements FuenteCasosRevision
{
    public const TIPO = 'caja.diferencia_caja';

    public function __construct(
        private readonly ServicioDiferenciasCaja $diferencias,
        private readonly Autorizador $autorizador,
    ) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Diferencias de caja (sobrantes y faltantes) pendientes de justificar o autorizar';
    }

    public function slaHorasPorOmision(): int
    {
        return 24;
    }

    public function eventos(): array
    {
        return ['caja.diferencia_registrada'];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['diferencia'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = DiferenciaCaja::query()->whereIn('estado', [EstadoDiferenciaCaja::Registrada->value, EstadoDiferenciaCaja::Justificada->value]);
        if ($filtro->sucursales !== null) {
            $consulta->whereIn('caja_id', Caja::query()->whereIn('sucursal_id', $filtro->sucursales === [] ? [0] : $filtro->sucursales)->select('id'));
        }
        $filtro->aplicar($consulta, null, null, 'registrada_en', 'monto');

        foreach ($consulta->lazyById(500, 'id') as $d) {
            yield $this->foto($d);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $d = DiferenciaCaja::query()->where('uuid', $fuenteUuid)->first();

        return $d === null ? null : $this->foto($d);
    }

    public function detalle(string $fuenteUuid): array
    {
        $d = DiferenciaCaja::query()->where('uuid', $fuenteUuid)->first();
        if ($d === null) {
            return [];
        }
        $caja = Caja::query()->find($d->caja_id, ['uuid', 'codigo', 'nombre']);

        return [
            'diferencia_uuid' => $d->uuid,
            'estado' => $d->estado->value,
            'origen' => $d->origen->value,
            'tipo_diferencia' => $d->tipo->value,
            'monto' => (string) $d->monto,
            'caja_uuid' => $caja?->uuid,
            'caja_codigo' => $caja?->codigo,
            'sesion_uuid' => (string) DB::table('sesiones_caja')->where('id', $d->sesion_id)->value('uuid'),
            'responsable_uuid' => (string) DB::table('users')->where('id', $d->responsable_usuario_id)->value('uuid'),
            'registrada_en' => $d->registrada_en->toIso8601String(),
            'justificada' => $d->justificacion !== null,
            'enlaces' => ['diferencia' => '/api/v1/caja/diferencias/'.$d->uuid],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        $acciones = [new AccionCaso('justificar', 'Registrar la justificación (el caso sigue abierto)', ['justificacion' => ['required', 'string', 'min:10', 'max:2000']], false, Permisos::DIFERENCIA_JUSTIFICAR)];
        if (($caso->referencias['estado'] ?? null) === EstadoDiferenciaCaja::Justificada->value) {
            $acciones[] = new AccionCaso('autorizar', 'Autorizar y contabilizar la diferencia', ['comentario' => ['nullable', 'string', 'max:1000']], true, Permisos::DIFERENCIA_AUTORIZAR);
        }

        return $acciones;
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        /** @var DiferenciaCaja $d */
        $d = DiferenciaCaja::query()->where('uuid', $caso->fuenteUuid)->firstOrFail();
        if ($accion === 'justificar') {
            $this->autorizador->verificar($usuario, Permisos::DIFERENCIA_JUSTIFICAR, Caja::query()->findOrFail($d->caja_id)->ambito());
            $d = $this->diferencias->justificar($d->uuid, $usuario, (string) $datos['justificacion']);
        } else {
            // Permiso, ámbito, monto y segregación los verifica ServicioDiferenciasCaja::autorizar.
            $d = $this->diferencias->autorizar($d->uuid, $usuario, isset($datos['comentario']) ? (string) $datos['comentario'] : null);
        }

        return new ResultadoResolucion($d->estado->value, [], ['diferencia_uuid' => $d->uuid]);
    }

    private function foto(DiferenciaCaja $d): CasoFuente
    {
        $caja = Caja::query()->find($d->caja_id, ['id', 'sucursal_id', 'codigo']);
        $rutaId = DB::table('rutas')->where('caja_id', $d->caja_id)->value('id');

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $d->uuid,
            pendiente: ! $d->estado->resuelta(),
            sucursalId: $caja?->sucursal_id,
            rutaId: $rutaId === null ? null : (int) $rutaId,
            monto: $d->monto,
            generadoPor: $d->responsable_usuario_id,
            ocurridoEn: $d->registrada_en,
            motivo: $d->tipo->value.'_'.$d->origen->value,
            resumen: 'Diferencia de caja '.($caja->codigo ?? '').': '.$d->tipo->value.' de '.$d->monto.' en '.$d->origen->value.' ('.$d->estado->value.')',
            prioridad: $d->origen->value === 'entrega' ? 1 : 2,
            involucrados: [$d->registrada_por],
            referencias: ['estado' => $d->estado->value, 'caja_codigo' => (string) ($caja->codigo ?? '')],
        );
    }
}
