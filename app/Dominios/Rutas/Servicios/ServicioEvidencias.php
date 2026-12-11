<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\TipoEvidencia;
use App\Dominios\Rutas\Modelos\Evidencia;
use App\Dominios\Rutas\Modelos\VisitaCampo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evidencias de visita en empresas/{empresa_uuid}/evidencias/{visita_uuid}/{uuid}.{ext}.
 * Idempotentes por (visita, hash SHA-256): reenviar el mismo archivo devuelve la evidencia existente.
 * Descarga solo mediante URL temporal (auditada).
 */
final class ServicioEvidencias
{
    public const DISCO = 'local';

    /** @var list<string> */
    public const MIMES = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'pdf'];

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  array{tipo?: string|null, capturado_en?: string|null, latitud?: float|null, longitud?: float|null, precision_metros?: float|null, offline?: bool|null}  $datos
     * @return array{0: Evidencia, 1: bool} [evidencia, repetida]
     */
    public function guardar(VisitaCampo $visita, UploadedFile $archivo, array $datos, User $usuario): array
    {
        $hash = (string) hash_file('sha256', (string) $archivo->getRealPath());

        /** @var Evidencia|null $existente */
        $existente = Evidencia::query()->where('visita_campo_id', $visita->id)->where('hash_sha256', $hash)->first();

        if ($existente !== null) {
            return [$existente, true];
        }

        $empresaUuid = (string) DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('uuid');
        $uuid = (string) Str::uuid7();
        $extension = strtolower($archivo->guessExtension() ?? $archivo->getClientOriginalExtension());
        $ruta = Storage::disk(self::DISCO)->putFileAs("empresas/{$empresaUuid}/evidencias/{$visita->uuid}", $archivo, "{$uuid}.{$extension}");
        abort_if($ruta === false, 503, 'No fue posible almacenar la evidencia.');

        try {
            $evidencia = DB::transaction(function () use ($visita, $archivo, $datos, $usuario, $hash, $uuid, $ruta): Evidencia {
                // La tabla es inmutable (trigger): la ubicación se escribe en el mismo INSERT.
                $ahora = CarbonImmutable::now();
                $tieneUbicacion = isset($datos['latitud'], $datos['longitud']);
                $fila = DB::selectOne(
                    'INSERT INTO evidencias (uuid, empresa_id, visita_campo_id, tipo, disco, ruta, mime, tamano_bytes, hash_sha256,
                            precision_metros, capturado_en, offline, subido_por, ubicacion, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                            CASE WHEN ? THEN ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography END, ?, ?)
                     RETURNING id',
                    [
                        $uuid, $visita->empresa_id, $visita->id, $datos['tipo'] ?? TipoEvidencia::Foto->value, self::DISCO, $ruta,
                        (string) $archivo->getMimeType(), (int) $archivo->getSize(), $hash, $datos['precision_metros'] ?? null,
                        isset($datos['capturado_en']) ? CarbonImmutable::parse($datos['capturado_en'])->format('Y-m-d H:i:s.uP') : null,
                        (bool) ($datos['offline'] ?? false), $usuario->id,
                        $tieneUbicacion, (float) ($datos['longitud'] ?? 0), (float) ($datos['latitud'] ?? 0), $ahora, $ahora,
                    ]
                );

                /** @var Evidencia $evidencia */
                $evidencia = Evidencia::query()->findOrFail((int) $fila->id);

                $this->auditoria->registrar('rutas.evidencia.subida', $evidencia, null, [
                    'visita_uuid' => $visita->uuid, 'hash_sha256' => $hash, 'mime' => $evidencia->mime, 'tamano_bytes' => $evidencia->tamano_bytes,
                ]);

                return $evidencia;
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISCO)->delete($ruta);

            throw $e;
        }

        return [$evidencia, false];
    }

    /**
     * @return array{url: string, expira_en: string}
     */
    public function urlTemporal(Evidencia $evidencia, int $minutos): array
    {
        $expira = CarbonImmutable::now()->addMinutes($minutos);
        $url = Storage::disk($evidencia->disco)->temporaryUrl($evidencia->ruta, $expira);
        DB::transaction(fn () => $this->auditoria->registrar('rutas.evidencia.descargada', $evidencia));

        return ['url' => $url, 'expira_en' => $expira->toIso8601String()];
    }
}
