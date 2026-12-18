<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Revisiones;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — gastos SOLICITADOS pendientes de autorización (simple o dual).
 *
 * Acciones = ServicioGastos: `autorizar` (permiso gastos.gasto.autorizar con límite por monto y segregación; con
 * autorización dual el caso sigue abierto hasta la última aprobación) y `rechazar` (gastos.gasto.rechazar).
 * Quienes ya votaron quedan como involucrados: no pueden volver a atenderlo desde la bandeja.
 */
final class FuenteCasosGastoPorAutorizar implements FuenteCasosRevision
{
    public const TIPO = 'gastos.gasto_por_autorizar';

    public function __construct(private readonly ServicioGastos $gastos) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Gastos solicitados pendientes de autorización';
    }

    public function slaHorasPorOmision(): int
    {
        return 48;
    }

    public function eventos(): array
    {
        return ['gastos.gasto_solicitado', 'gastos.gasto_preautorizado', 'gastos.gasto_autorizado', 'gastos.gasto_rechazado', 'gastos.gasto_cancelado'];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['gasto'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = Gasto::query()->where('estado', EstadoGasto::Solicitado->value);
        $filtro->aplicar($consulta, 'sucursal_id', 'atribuido_ruta_id', 'solicitado_en', 'total');

        foreach ($consulta->lazyById(500, 'id') as $g) {
            yield $this->foto($g);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $g = Gasto::query()->where('uuid', $fuenteUuid)->first();

        return $g === null ? null : $this->foto($g);
    }

    public function detalle(string $fuenteUuid): array
    {
        $g = Gasto::query()->where('uuid', $fuenteUuid)->first();
        if ($g === null) {
            return [];
        }

        return [
            'gasto_uuid' => $g->uuid,
            'folio' => $g->folio,
            'estado' => $g->estado->value,
            'concepto' => $g->concepto,
            'total' => (string) $g->total,
            'fecha_gasto' => $g->fecha_gasto->toDateString(),
            'medio_pago' => $g->medio_pago->value,
            'aprobaciones_requeridas' => $g->aprobaciones_requeridas,
            'aprobaciones' => DB::table('autorizaciones_gasto')->where('gasto_id', $g->id)->where('decision', 'aprobado')->count(),
            'solicitante_uuid' => (string) DB::table('users')->where('id', $g->solicitado_por)->value('uuid'),
            'enlaces' => ['gasto' => '/api/v1/gastos/'.$g->uuid],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        return [
            new AccionCaso('autorizar', 'Autorizar el gasto', ['comentario' => ['nullable', 'string', 'max:500']], true, Permisos::GASTO_AUTORIZAR),
            new AccionCaso('rechazar', 'Rechazar el gasto', ['motivo' => ['required', 'string', 'min:5', 'max:500']], true, Permisos::GASTO_RECHAZAR),
        ];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        /** @var Gasto $g */
        $g = Gasto::query()->where('uuid', $caso->fuenteUuid)->firstOrFail();
        // Permiso, ámbito, monto y segregación los verifica ServicioGastos.
        $g = $accion === 'autorizar'
            ? $this->gastos->autorizar($g, $usuario, isset($datos['comentario']) ? (string) $datos['comentario'] : null)
            : $this->gastos->rechazar($g, $usuario, (string) $datos['motivo']);

        return new ResultadoResolucion($g->estado->value, [], ['gasto_uuid' => $g->uuid]);
    }

    private function foto(Gasto $g): CasoFuente
    {
        $votaron = DB::table('autorizaciones_gasto')->where('gasto_id', $g->id)->pluck('usuario_id')->map(fn ($v) => (int) $v)->all();

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $g->uuid,
            pendiente: $g->estado === EstadoGasto::Solicitado,
            sucursalId: $g->sucursal_id,
            rutaId: $g->atribuido_ruta_id,
            monto: $g->total,
            generadoPor: $g->solicitado_por,
            ocurridoEn: $g->solicitado_en ?? $g->registrado_en,
            motivo: $g->aprobaciones_requeridas > 1 ? 'autorizacion_dual' : 'autorizacion',
            resumen: 'Gasto '.$g->folio.' por '.$g->total.' pendiente de autorización',
            prioridad: 3,
            involucrados: array_values($votaron),
            referencias: ['gasto_folio' => $g->folio, 'aprobaciones' => (string) count($votaron)],
        );
    }
}
