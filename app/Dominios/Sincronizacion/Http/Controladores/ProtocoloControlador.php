<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Controladores;

use App\Dominios\Sincronizacion\Permisos;
use App\Dominios\Sincronizacion\Servicios\ConfiguracionSincronizacion;
use App\Dominios\Sincronizacion\Servicios\ServicioInicio;
use App\Dominios\Sincronizacion\Servicios\ServicioPaquetes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Inicio (saludo), descarga incremental del paquete y acuse. Ver docs/sincronizacion.md.
 */
final class ProtocoloControlador extends ControladorSincronizacion
{
    public function inicio(Request $request, ServicioInicio $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::SINCRONIZAR_PROPIO);
        $request->validate([
            'version_app' => ['required', 'string', 'max:40'],
            'reloj_dispositivo' => ['required', 'date'],
            'version_protocolo' => ['nullable', 'string', 'max:10'],
        ]);

        return response()->json(['data' => $servicio->iniciar($usuario, $this->dispositivo($request), [
            'version_app' => $request->string('version_app')->toString(),
            'reloj_dispositivo' => $request->string('reloj_dispositivo')->toString(),
            'version_protocolo' => $request->filled('version_protocolo') ? $request->string('version_protocolo')->toString() : null,
        ])]);
    }

    public function paquete(Request $request, ServicioPaquetes $servicio, ConfiguracionSincronizacion $config): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::SINCRONIZAR_PROPIO);
        $request->validate([
            'secciones' => ['nullable', 'string', 'max:500'],
            'cursores' => ['nullable', 'array'],
            'cursores.*' => ['nullable', 'string', 'max:200'],
            'limite' => ['nullable', 'integer', 'min:1'],
        ]);

        $secciones = $request->filled('secciones')
            ? array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $request->input('secciones'))))))
            : null;
        /** @var array<string, string|null> $cursores */
        $cursores = array_map(fn ($c) => $c === null || $c === '' ? null : (string) $c, (array) $request->input('cursores', []));
        $maximo = $config->entero($this->contexto->idRequerido(), 'sincronizacion.paquete.limite_elementos');
        $limite = min($maximo, $request->integer('limite', $maximo));

        $datos = $servicio->generar($usuario, $this->dispositivo($request), $secciones, $cursores, $limite);

        return response()->json(['data' => $datos])
            ->header('Cache-Control', 'no-store')
            ->header('X-Paquete-Uuid', (string) $datos['paquete_uuid'])
            ->header('X-Paquete-Hash', (string) $datos['hash_contenido']);
    }

    public function acuse(Request $request, ServicioPaquetes $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::SINCRONIZAR_PROPIO);
        $datos = $request->validate([
            'paquete_uuid' => ['nullable', 'uuid', 'required_without:cambios_pendientes'],
            'cambios_pendientes' => ['nullable', 'array', 'max:1000'],
            'cambios_pendientes.*' => ['uuid'],
        ]);

        return response()->json(['data' => $servicio->acusar(
            $usuario,
            $this->dispositivo($request),
            $datos['paquete_uuid'] ?? null,
            array_values(array_map('strval', $datos['cambios_pendientes'] ?? [])),
        )]);
    }
}
