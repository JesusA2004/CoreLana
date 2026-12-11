<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Sincronizacion\Modelos\CambioPendienteEntrega;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Avisos servidor → dispositivo con entrega garantizada (se reenvían en cada descarga hasta el acuse).
 *
 * Contrato para otros dominios (llamar dentro de su transacción de negocio):
 *   app(ServicioCambiosPendientes::class)->registrarParaUsuario($gestorId, 'cliente_retirado', 'creditos',
 *       ['credito_uuid' => …, 'mensaje' => 'La cuenta fue reasignada'], seccion: 'cartera', clave: 'credito:<uuid>');
 *
 * Tipos sugeridos: cliente_retirado, cuenta_deposito_cambiada, plantilla_nueva, resincronizar_seccion
 * (datos.seccion), borrar_datos_locales (dispositivo extraviado), aviso. Datos sin PII completa.
 * Se registra una fila por cada dispositivo autorizado del usuario al momento del registro.
 */
final class ServicioCambiosPendientes
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * @param  array<string, mixed>  $datos
     * @return list<string> uuids registrados
     */
    public function registrarParaUsuario(int $usuarioId, string $tipo, string $origen, array $datos = [], ?string $seccion = null, ?string $clave = null, int $prioridad = 5): array
    {
        $dispositivos = DB::table('dispositivos')
            ->where('empresa_id', $this->contexto->idRequerido())
            ->where('usuario_id', $usuarioId)
            ->where('estado', 'autorizado')
            ->pluck('id');

        $uuids = [];
        foreach ($dispositivos as $id) {
            $uuids[] = $this->registrarParaDispositivo((int) $id, $tipo, $origen, $datos, $seccion, $clave, $prioridad, $usuarioId);
        }

        return $uuids;
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function registrarParaDispositivo(int $dispositivoId, string $tipo, string $origen, array $datos = [], ?string $seccion = null, ?string $clave = null, int $prioridad = 5, ?int $usuarioId = null): string
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $tipo)) {
            throw new InvalidArgumentException("Tipo de cambio pendiente inválido: {$tipo}");
        }

        $cambio = CambioPendienteEntrega::query()->create([
            'dispositivo_id' => $dispositivoId,
            'usuario_id' => $usuarioId,
            'tipo' => $tipo,
            'seccion' => $seccion,
            'clave' => $clave,
            'datos' => $datos,
            'prioridad' => $prioridad,
            'origen' => $origen,
            'registrado_en' => CarbonImmutable::now(),
        ]);

        return $cambio->uuid;
    }

    /**
     * @return Collection<int, CambioPendienteEntrega>
     */
    public function pendientes(int $dispositivoId): Collection
    {
        return CambioPendienteEntrega::query()
            ->where('dispositivo_id', $dispositivoId)
            ->whereNull('acusado_en')
            ->orderBy('prioridad')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    public function contarPendientes(int $dispositivoId): int
    {
        return CambioPendienteEntrega::query()->where('dispositivo_id', $dispositivoId)->whereNull('acusado_en')->count();
    }
}
