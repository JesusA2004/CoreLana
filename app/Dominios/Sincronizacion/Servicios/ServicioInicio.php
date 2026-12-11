<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Saludo inicial del protocolo: registra versión de app, reloj y contacto; devuelve hora del servidor, desfase,
 * versión mínima, secciones disponibles con su cursor acusado, cambios pendientes y parámetros del protocolo.
 * Nunca bloquea la subida de operaciones: una app desactualizada sigue pudiendo entregar lo capturado.
 */
final class ServicioInicio
{
    public const VERSION_PROTOCOLO = '1';

    public function __construct(
        private readonly EstadoDispositivos $estados,
        private readonly RegistroSincronizacion $registro,
        private readonly ServicioCambiosPendientes $pendientes,
        private readonly ConfiguracionSincronizacion $config,
        private readonly Autorizador $autorizador,
    ) {}

    /**
     * @param  array{version_app: string, reloj_dispositivo: string, version_protocolo?: string|null}  $datos
     * @return array<string, mixed>
     */
    public function iniciar(User $usuario, Dispositivo $dispositivo, array $datos): array
    {
        $empresaId = $dispositivo->empresa_id;
        $ahora = CarbonImmutable::now();
        $reloj = CarbonImmutable::parse($datos['reloj_dispositivo']);
        $desfase = (int) round(($ahora->getTimestampMs() - $reloj->getTimestampMs()) / 1000);
        $tolerancia = $this->config->entero($empresaId, 'sincronizacion.reloj.tolerancia_segundos');
        $minima = $this->config->texto($empresaId, 'sincronizacion.app.version_minima');

        $estado = DB::transaction(function () use ($usuario, $dispositivo, $datos, $ahora, $reloj, $desfase) {
            $estado = $this->estados->bloquear($dispositivo);
            $estado->forceFill([
                'usuario_id' => $usuario->id,
                'plataforma' => $dispositivo->plataforma->value,
                'version_app' => mb_substr($datos['version_app'], 0, 40),
                'version_protocolo' => $datos['version_protocolo'] ?? self::VERSION_PROTOCOLO,
                'desfase_reloj_segundos' => $desfase,
                'reloj_dispositivo_en' => $reloj,
                'ultimo_inicio_en' => $ahora,
                'ultimo_contacto_en' => $ahora,
            ])->save();

            return $estado;
        });

        $secciones = [];
        foreach ($this->registro->proveedores() as $nombre => $proveedor) {
            $permiso = $proveedor->permisoRequerido();
            $secciones[] = [
                'seccion' => $nombre,
                'permitida' => $permiso === null || $this->autorizador->puede($usuario, $permiso),
                'version_acusada' => $estado->versionSeccion($nombre),
                'cursor' => $estado->cursorSeccion($nombre),
            ];
        }

        $conteos = OperacionOffline::query()->where('dispositivo_id', $dispositivo->id)
            ->whereIn('estado', [EstadoOperacionOffline::Recibida->value, EstadoOperacionOffline::EnRevision->value])
            ->groupBy('estado')->selectRaw('estado, count(*) AS total')->pluck('total', 'estado');

        return [
            'protocolo' => self::VERSION_PROTOCOLO,
            'hora_servidor' => $ahora->toIso8601String(),
            'desfase_reloj_segundos' => $desfase,
            'reloj_desfasado' => abs($desfase) > $tolerancia,
            'version_minima_app' => $minima,
            'actualizacion_requerida' => version_compare(self::normalizarVersion($datos['version_app']), self::normalizarVersion($minima), '<'),
            'dispositivo' => ['uuid' => $dispositivo->uuid, 'numero_corto' => $estado->numero_corto],
            'secciones' => $secciones,
            'cambios_pendientes' => $this->pendientes->contarPendientes($dispositivo->id),
            'operaciones' => [
                'recibidas' => (int) ($conteos[EstadoOperacionOffline::Recibida->value] ?? 0),
                'en_revision' => (int) ($conteos[EstadoOperacionOffline::EnRevision->value] ?? 0),
            ],
            'tipos_operacion' => array_keys($this->registro->manejadores()),
            'configuracion' => [
                'max_lote_operaciones' => $this->config->entero($empresaId, 'sincronizacion.lote.max_operaciones'),
                'retencion_local_dias' => $this->config->entero($empresaId, 'sincronizacion.retencion_local_dias'),
                'limite_elementos_pagina' => $this->config->entero($empresaId, 'sincronizacion.paquete.limite_elementos'),
                'tolerancia_reloj_segundos' => $tolerancia,
                'reintento' => [
                    'base_segundos' => $this->config->entero($empresaId, 'sincronizacion.reintento.base_segundos'),
                    'max_segundos' => $this->config->entero($empresaId, 'sincronizacion.reintento.max_segundos'),
                ],
                'folios' => [
                    'series' => $this->config->lista($empresaId, 'sincronizacion.folios.series'),
                    'tamano_bloque' => $this->config->entero($empresaId, 'sincronizacion.folios.tamano_bloque'),
                ],
            ],
        ];
    }

    private static function normalizarVersion(string $version): string
    {
        return preg_replace('/[^0-9.].*$/', '', trim($version)) ?: '0';
    }
}
