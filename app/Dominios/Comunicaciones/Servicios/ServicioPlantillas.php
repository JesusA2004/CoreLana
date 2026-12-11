<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Correo\CorreoNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Modelos\PlantillaMensaje;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Plantillas versionadas por (clave, canal, idioma). Guardar valida los marcadores contra
 * la lista blanca (marcador desconocido = rechazo). Editar crea versión nueva; las
 * notificaciones ya generadas conservan el texto con el que se enviaron.
 */
final class ServicioPlantillas
{
    public function __construct(
        private readonly RenderizadorPlantillas $renderizador,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
        private readonly ConfiguracionComunicaciones $configuracion,
    ) {}

    public function crear(string $clave, CanalNotificacion $canal, string $idioma, CategoriaNotificacion $categoria, ?string $asunto, string $cuerpo, ?int $usuarioId): PlantillaMensaje
    {
        $this->validarContenido($canal, $asunto, $cuerpo);

        return DB::transaction(function () use ($clave, $canal, $idioma, $categoria, $asunto, $cuerpo, $usuarioId): PlantillaMensaje {
            $versiones = PlantillaMensaje::query()->where('clave', $clave)->where('canal', $canal->value)->where('idioma', $idioma)->lockForUpdate()->get();
            if ($versiones->contains('activa', true)) {
                throw new ErrorComunicaciones('Ya existe una plantilla activa para esa clave, canal e idioma; edítela para crear una nueva versión.');
            }

            $plantilla = PlantillaMensaje::query()->create([
                'clave' => $clave, 'canal' => $canal, 'idioma' => $idioma, 'categoria' => $categoria,
                'version' => ((int) $versiones->max('version')) + 1,
                'asunto' => $asunto, 'cuerpo' => $cuerpo, 'activa' => true, 'creada_por' => $usuarioId,
            ]);
            $this->auditoria->registrar('comunicaciones.plantilla.creada', $plantilla, null, ['clave' => $clave, 'canal' => $canal->value, 'version' => $plantilla->version]);

            return $plantilla;
        });
    }

    public function actualizar(PlantillaMensaje $actual, ?string $asunto, string $cuerpo, ?CategoriaNotificacion $categoria, ?int $usuarioId): PlantillaMensaje
    {
        $this->validarContenido($actual->canal, $asunto, $cuerpo);

        return DB::transaction(function () use ($actual, $asunto, $cuerpo, $categoria, $usuarioId): PlantillaMensaje {
            $versiones = PlantillaMensaje::query()->where('clave', $actual->clave)->where('canal', $actual->canal->value)->where('idioma', $actual->idioma)->lockForUpdate()->get();
            $vigente = $versiones->firstWhere('id', $actual->id);
            if (! $vigente instanceof PlantillaMensaje || ! $vigente->activa) {
                throw new ErrorComunicaciones('Solo se puede editar la versión activa de la plantilla.');
            }

            $vigente->forceFill(['activa' => false])->save();
            $nueva = PlantillaMensaje::query()->create([
                'clave' => $vigente->clave, 'canal' => $vigente->canal, 'idioma' => $vigente->idioma,
                'categoria' => $categoria ?? $vigente->categoria,
                'version' => ((int) $versiones->max('version')) + 1,
                'asunto' => $asunto, 'cuerpo' => $cuerpo, 'activa' => true, 'creada_por' => $usuarioId,
            ]);
            $this->auditoria->registrar('comunicaciones.plantilla.versionada', $nueva, ['version' => $vigente->version], ['version' => $nueva->version]);

            return $nueva;
        });
    }

    public function desactivar(PlantillaMensaje $plantilla): void
    {
        DB::transaction(function () use ($plantilla): void {
            $plantilla->forceFill(['activa' => false])->save();
            $this->auditoria->registrar('comunicaciones.plantilla.desactivada', $plantilla);
        });
    }

    /**
     * Vista previa con datos de ejemplo (más los datos de ejemplo que envíe el usuario,
     * solo para marcadores de la lista blanca).
     *
     * @param  array<string, mixed>  $datos
     * @return array{asunto: string|null, cuerpo: string, html: string|null}
     */
    public function previsualizar(CanalNotificacion $canal, ?string $asunto, string $cuerpo, array $datos = []): array
    {
        $this->renderizador->validar($asunto ?? '', $cuerpo);

        $ejemplo = CatalogoMarcadores::datosEjemplo();
        foreach (array_keys(CatalogoMarcadores::todos()) as $marcador) {
            $valor = data_get($datos, $marcador);
            if (is_scalar($valor)) {
                data_set($ejemplo, $marcador, (string) $valor);
            }
        }

        $asuntoTexto = $asunto !== null ? $this->renderizador->texto($asunto, $ejemplo) : null;
        $cuerpoTexto = $this->renderizador->texto($cuerpo, $ejemplo);
        $html = null;

        if ($canal === CanalNotificacion::Email) {
            $empresaId = $this->contexto->idRequerido();
            $html = (new CorreoNotificacion(
                (string) $asuntoTexto,
                $cuerpoTexto,
                $this->configuracion->nombreEmpresa($empresaId),
                $this->configuracion->remitente($empresaId),
                'recordatorio_pago',
            ))->render();
        }

        return ['asunto' => $asuntoTexto, 'cuerpo' => $cuerpoTexto, 'html' => $html];
    }

    private function validarContenido(CanalNotificacion $canal, ?string $asunto, string $cuerpo): void
    {
        if ($canal === CanalNotificacion::Email && ($asunto === null || trim($asunto) === '')) {
            throw new ErrorComunicaciones('Las plantillas de correo requieren asunto.');
        }

        $this->renderizador->validar($asunto ?? '', $cuerpo);
    }
}
