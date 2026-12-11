<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Excepciones\ErrorSincronizacion;
use App\Dominios\Sincronizacion\Modelos\CambioPendienteEntrega;
use App\Dominios\Sincronizacion\Modelos\PaqueteSincronizacion;
use App\Dominios\Sincronizacion\Proveedores\ProveedorPorInstantanea;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Descarga incremental (paquete) y acuse (ADR 0006, entrega servidor → dispositivo).
 *
 * El servidor NO da por entregado nada al responder la descarga: solo el acuse del manifiesto mueve la línea base
 * del dispositivo (secciones por instantánea), el cursor acusado (secciones por cursor) y marca los cambios
 * pendientes incluidos. Un acuse repetido es idempotente; el acuse de un manifiesto generado sobre una versión
 * ya superada se ignora por sección ("obsoleta") para no retroceder la línea base.
 */
final class ServicioPaquetes
{
    public function __construct(
        private readonly RegistroSincronizacion $registro,
        private readonly EstadoDispositivos $estados,
        private readonly ServicioCambiosPendientes $pendientes,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  list<string>|null  $secciones  null = todas
     * @param  array<string, string|null>  $cursores
     * @return array<string, mixed>
     */
    public function generar(User $usuario, Dispositivo $dispositivo, ?array $secciones, array $cursores, int $limite): array
    {
        $estado = $this->estados->asegurar($dispositivo);
        $disponibles = $this->registro->proveedores();
        $solicitadas = $secciones ?? array_keys($disponibles);

        $desconocidas = array_values(array_diff($solicitadas, array_keys($disponibles)));
        if ($desconocidas !== []) {
            throw new ErrorSincronizacion('seccion_desconocida', 'Sección de sincronización desconocida.', 422, ['secciones' => $desconocidas]);
        }

        $paginas = [];
        $manifiesto = [];
        $omitidas = [];
        $total = 0;

        foreach ($solicitadas as $seccion) {
            $proveedor = $disponibles[$seccion];
            $permiso = $proveedor->permisoRequerido();
            if ($permiso !== null && ! $this->autorizador->puede($usuario, $permiso)) {
                $omitidas[] = ['seccion' => $seccion, 'motivo' => 'sin_permiso'];

                continue;
            }

            $cursor = $cursores[$seccion] ?? null;
            $versionBase = $estado->versionSeccion($seccion);
            $pagina = $proveedor->cambiosDesde($usuario, $dispositivo, $cursor, $limite);
            $instantanea = $proveedor instanceof ProveedorPorInstantanea;

            $manifiesto[$seccion] = [
                'instantanea' => $instantanea,
                'version_base' => $instantanea ? (int) $pagina->versionBase : $versionBase,
                'version' => $instantanea ? (int) ltrim((string) $pagina->siguienteCursor, 'v') : ($pagina->vacia() ? $versionBase : $versionBase + 1),
                'cursor_entrada' => $cursor,
                'siguiente_cursor' => $pagina->siguienteCursor,
                'reinicio' => $pagina->reinicio,
                'hay_mas' => $pagina->hayMas,
                'upserts' => count($pagina->upserts),
                'eliminados' => count($pagina->eliminados),
                'huellas' => (object) $pagina->huellas,
            ];
            $paginas[] = $pagina->aArreglo();
            $total += $pagina->total();
        }

        $uuid = (string) Str::uuid7();
        $ahora = CarbonImmutable::now();
        $avisos = $this->pendientes->pendientes($dispositivo->id);
        $avisosArreglo = $avisos->map(fn (CambioPendienteEntrega $c) => $c->aArreglo())->values()->all();

        $contenido = json_encode(['secciones' => $paginas, 'cambios_pendientes' => $avisosArreglo], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $hash = hash('sha256', $contenido);

        DB::transaction(function () use ($uuid, $dispositivo, $usuario, $manifiesto, $avisos, $total, $contenido, $hash, $ahora, $estado): void {
            PaqueteSincronizacion::query()->create([
                'uuid' => $uuid,
                'dispositivo_id' => $dispositivo->id,
                'usuario_id' => $usuario->id,
                'secciones' => $manifiesto,
                'cambios_pendientes' => $avisos->pluck('uuid')->values()->all(),
                'total_elementos' => $total,
                'tamano_bytes' => strlen($contenido),
                'hash_contenido' => $hash,
                'generado_en' => $ahora,
            ]);

            if ($avisos->isNotEmpty()) {
                CambioPendienteEntrega::query()->whereIn('id', $avisos->pluck('id')->all())->update([
                    'envios' => DB::raw('envios + 1'),
                    'ultimo_envio_en' => $ahora,
                ]);
            }

            $estado->forceFill(['ultimo_paquete_en' => $ahora, 'ultimo_contacto_en' => $ahora, 'usuario_id' => $usuario->id])->save();
        });

        return [
            'paquete_uuid' => $uuid,
            'generado_en' => $ahora->toIso8601String(),
            'hash_contenido' => $hash,
            'tamano_bytes' => strlen($contenido),
            'total_elementos' => $total,
            'hay_mas' => collect($manifiesto)->contains(fn (array $s) => $s['hay_mas']),
            'secciones' => $paginas,
            'cambios_pendientes' => $avisosArreglo,
            'omitidas' => $omitidas,
        ];
    }

    /**
     * @param  list<string>  $cambiosPendientes  uuids acusados
     * @return array<string, mixed>
     */
    public function acusar(User $usuario, Dispositivo $dispositivo, ?string $paqueteUuid, array $cambiosPendientes): array
    {
        return DB::transaction(function () use ($usuario, $dispositivo, $paqueteUuid, $cambiosPendientes): array {
            $estado = $this->estados->bloquear($dispositivo);
            $ahora = CarbonImmutable::now();
            $resultadoSecciones = [];
            $repetido = false;
            $paquete = null;

            if ($paqueteUuid !== null) {
                $paquete = PaqueteSincronizacion::query()->where('uuid', $paqueteUuid)->where('dispositivo_id', $dispositivo->id)->lockForUpdate()->first();

                if ($paquete === null) {
                    throw new ErrorSincronizacion('paquete_desconocido', 'El paquete no existe o no pertenece a este dispositivo.', 404);
                }

                $repetido = $paquete->acusado_en !== null;
                $versiones = $estado->versiones_acusadas;

                foreach ($paquete->secciones as $seccion => $m) {
                    if ($repetido) {
                        $resultadoSecciones[] = ['seccion' => $seccion, 'resultado' => 'ya_acusada', 'siguiente_cursor' => $estado->cursorSeccion($seccion)];

                        continue;
                    }

                    $actual = (int) ($versiones[$seccion]['version'] ?? 0);
                    if ((int) $m['version_base'] !== $actual) {
                        $resultadoSecciones[] = ['seccion' => $seccion, 'resultado' => 'obsoleta', 'siguiente_cursor' => $estado->cursorSeccion($seccion)];

                        continue;
                    }

                    if ((int) $m['version'] === $actual) {
                        $resultadoSecciones[] = ['seccion' => $seccion, 'resultado' => 'sin_cambios', 'siguiente_cursor' => $m['siguiente_cursor']];

                        continue;
                    }

                    if ($m['instantanea']) {
                        $this->aplicarHuellas($dispositivo, (string) $seccion, (array) $m['huellas'], (bool) $m['reinicio'], $paquete->id, $ahora);
                    }

                    $versiones[$seccion] = ['version' => (int) $m['version'], 'cursor' => $m['siguiente_cursor'], 'acusado_en' => $ahora->toIso8601String()];
                    $resultadoSecciones[] = ['seccion' => $seccion, 'resultado' => 'aplicada', 'siguiente_cursor' => $m['siguiente_cursor']];
                }

                if (! $repetido) {
                    $paquete->forceFill(['acusado_en' => $ahora])->save();
                    $estado->versiones_acusadas = $versiones;
                }
            }

            $acusados = $cambiosPendientes === [] ? 0 : CambioPendienteEntrega::query()
                ->where('dispositivo_id', $dispositivo->id)
                ->whereIn('uuid', $cambiosPendientes)
                ->whereNull('acusado_en')
                ->update(['acusado_en' => $ahora, 'paquete_acuse_id' => $paquete?->id, 'updated_at' => $ahora]);

            $estado->forceFill(['ultimo_acuse_en' => $ahora, 'ultimo_contacto_en' => $ahora, 'usuario_id' => $usuario->id])->save();

            if ($acusados > 0) {
                $this->auditoria->registrar('sincronizacion.cambios_pendientes.acusados', $dispositivo, null, null, [
                    'cantidad' => $acusados, 'paquete_uuid' => $paqueteUuid,
                ]);
            }

            return [
                'paquete_uuid' => $paqueteUuid,
                'repetido' => $repetido,
                'secciones' => $resultadoSecciones,
                'cambios_pendientes_acusados' => $acusados,
            ];
        });
    }

    /**
     * @param  array<string, string|null>  $huellas
     */
    private function aplicarHuellas(Dispositivo $dispositivo, string $seccion, array $huellas, bool $reinicio, int $paqueteId, CarbonImmutable $ahora): void
    {
        $base = DB::table('estado_elementos_dispositivo')
            ->where('empresa_id', $dispositivo->empresa_id)
            ->where('dispositivo_id', $dispositivo->id)
            ->where('seccion', $seccion);

        if ($reinicio) {
            (clone $base)->delete();
        }

        $bajas = array_keys(array_filter($huellas, fn ($h) => $h === null));
        if ($bajas !== []) {
            (clone $base)->whereIn('clave', array_map('strval', $bajas))->delete();
        }

        $altas = [];
        foreach ($huellas as $clave => $hash) {
            if ($hash !== null) {
                $altas[] = [
                    'empresa_id' => $dispositivo->empresa_id,
                    'dispositivo_id' => $dispositivo->id,
                    'seccion' => $seccion,
                    'clave' => (string) $clave,
                    'hash' => $hash,
                    'paquete_id' => $paqueteId,
                    'acusado_en' => $ahora,
                ];
            }
        }

        foreach (array_chunk($altas, 500) as $lote) {
            DB::table('estado_elementos_dispositivo')->upsert($lote, ['empresa_id', 'dispositivo_id', 'seccion', 'clave'], ['hash', 'paquete_id', 'acusado_en']);
        }
    }
}
