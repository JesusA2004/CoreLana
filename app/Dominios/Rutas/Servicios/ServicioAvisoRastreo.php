<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\AvisoRastreo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Aviso de privacidad del rastreo en jornada: versión vigente y aceptación por usuario.
 *
 * Versión vigente (en orden):
 *  1. `publicado`: el aviso más reciente de avisos_rastreo con vigente_desde ≤ ahora (inmutable).
 *  2. `configuracion`: rutas.aviso_privacidad.version_vigente (texto del sistema con esa versión).
 *  3. `sistema`: texto del sistema, versión SISTEMA (informativo: no se exige una versión exacta).
 *
 * Con 1 o 2 la versión es EXIGIBLE: iniciar jornada con otra versión responde rutas.aviso_desactualizado.
 * Cada aceptación queda en aceptaciones_aviso_rastreo (inmutable) con la huella SHA-256 del texto
 * aceptado, una vez por usuario y versión; se acepta desde la app o al iniciar la jornada.
 */
final class ServicioAvisoRastreo
{
    public const VERSION_SISTEMA = 'sistema-1';

    public const TITULO_SISTEMA = 'Aviso de ubicación de trabajo';

    public const TEXTO_SISTEMA = 'Mientras tu jornada de campo está abierta, la app comparte tu ubicación con tu sucursal para '
        .'registrar tus visitas y tu recorrido, y para avisarte (a ti y a tu gerente) si sales de tu ruta. Solo se registra '
        .'dentro de tu horario de jornada: fuera de horario o con la jornada cerrada el rastreo queda en pausa y no se guarda '
        .'ninguna ubicación. Mientras comparte tu ubicación, la app muestra el aviso visible «Ubicación de trabajo activa», '
        .'también con la pantalla apagada. Tu gerente y tu supervisor pueden ver tu última posición y el recorrido de la '
        .'jornada; cada consulta queda registrada. Puedes cerrar tu jornada en cualquier momento para detener el rastreo.';

    public function __construct(
        private readonly ConfiguracionRutas $config,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @return array{version: string, titulo: string, texto: string, vigente_desde: string|null, uuid: string|null, origen: string, exigible: bool, aviso_id: int|null}
     */
    public function vigente(int $empresaId, ?CarbonImmutable $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();

        /** @var AvisoRastreo|null $aviso */
        $aviso = AvisoRastreo::query()->where('vigente_desde', '<=', $ahora)->orderByDesc('vigente_desde')->orderByDesc('id')->first();

        if ($aviso !== null) {
            return [
                'version' => $aviso->version, 'titulo' => $aviso->titulo, 'texto' => $aviso->texto,
                'vigente_desde' => $aviso->vigente_desde->toIso8601String(), 'uuid' => $aviso->uuid,
                'origen' => 'publicado', 'exigible' => true, 'aviso_id' => $aviso->id,
            ];
        }

        $configurada = $this->config->texto($empresaId, 'rutas.aviso_privacidad.version_vigente');

        return [
            'version' => $configurada !== '' ? $configurada : self::VERSION_SISTEMA,
            'titulo' => self::TITULO_SISTEMA,
            'texto' => self::TEXTO_SISTEMA,
            'vigente_desde' => null,
            'uuid' => null,
            'origen' => $configurada !== '' ? 'configuracion' : 'sistema',
            'exigible' => $configurada !== '',
            'aviso_id' => null,
        ];
    }

    /**
     * Estado del aviso para el usuario: la versión vigente y si ya la aceptó (si no es exigible, si
     * aceptó alguna versión).
     *
     * @return array{version: string, titulo: string, texto: string, vigente_desde: string|null, uuid: string|null, origen: string, exigible: bool, aceptado: bool, aceptado_en: string|null}
     */
    public function estado(User $usuario, int $empresaId): array
    {
        $vigente = $this->vigente($empresaId);
        // Aviso no exigible (texto del sistema): basta con haber aceptado alguna versión.
        $aceptado = DB::table('aceptaciones_aviso_rastreo')->where('empresa_id', $empresaId)->where('usuario_id', $usuario->id)
            ->when($vigente['exigible'], fn ($q) => $q->where('version', $vigente['version']))
            ->orderByDesc('aceptado_en')->value('aceptado_en');
        unset($vigente['aviso_id']);

        return $vigente + [
            'aceptado' => $aceptado !== null,
            'aceptado_en' => $aceptado === null ? null : CarbonImmutable::parse((string) $aceptado)->toIso8601String(),
        ];
    }

    /**
     * Registra la aceptación de $version (idempotente: una vez por usuario y versión). Una versión
     * distinta de la vigente exigible se rechaza.
     */
    public function aceptar(User $usuario, int $empresaId, string $version, string $origen, ?int $dispositivoId): CarbonImmutable
    {
        $vigente = $this->vigente($empresaId);

        if ($vigente['exigible'] && $version !== $vigente['version']) {
            throw new ErrorRutas('aviso_desactualizado', 'Debe aceptar la versión vigente del aviso de privacidad.', 422, ['version_vigente' => $vigente['version']]);
        }

        $ahora = CarbonImmutable::now();
        $texto = $version === $vigente['version'] ? $vigente['texto'] : self::TEXTO_SISTEMA;

        return DB::transaction(function () use ($usuario, $empresaId, $version, $origen, $dispositivoId, $vigente, $texto, $ahora): CarbonImmutable {
            $insertadas = DB::table('aceptaciones_aviso_rastreo')->insertOrIgnore([
                'empresa_id' => $empresaId,
                'usuario_id' => $usuario->id,
                'aviso_id' => $version === $vigente['version'] ? $vigente['aviso_id'] : null,
                'version' => $version,
                'huella_texto' => hash('sha256', $texto),
                'aceptado_en' => $ahora,
                'dispositivo_id' => $dispositivoId,
                'origen' => $origen,
                'created_at' => $ahora,
            ]);

            if ($insertadas > 0) {
                $this->auditoria->registrar('rutas.aviso_rastreo.aceptado', null, null, ['version' => $version, 'origen' => $origen], ['usuario_id' => $usuario->id]);

                return $ahora;
            }

            return CarbonImmutable::parse((string) DB::table('aceptaciones_aviso_rastreo')->where('empresa_id', $empresaId)
                ->where('usuario_id', $usuario->id)->where('version', $version)->value('aceptado_en'));
        });
    }

    public function publicar(User $actor, string $version, string $titulo, string $texto, ?CarbonImmutable $vigenteDesde = null): AvisoRastreo
    {
        if (AvisoRastreo::query()->where('version', $version)->exists()) {
            throw new ErrorRutas('aviso_version_existente', 'Ya existe un aviso con esa versión: publique una versión nueva.', 409);
        }

        return DB::transaction(function () use ($actor, $version, $titulo, $texto, $vigenteDesde): AvisoRastreo {
            $aviso = AvisoRastreo::query()->create([
                'version' => $version,
                'titulo' => $titulo,
                'texto' => $texto,
                'vigente_desde' => $vigenteDesde ?? CarbonImmutable::now(),
                'publicado_por' => $actor->id,
            ]);
            $this->auditoria->registrar('rutas.aviso_rastreo.publicado', $aviso, null, ['version' => $version, 'vigente_desde' => $aviso->vigente_desde->toIso8601String()]);

            return $aviso;
        });
    }
}
