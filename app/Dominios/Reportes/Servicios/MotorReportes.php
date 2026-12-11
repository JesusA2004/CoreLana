<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Datos\DisenoReporte;
use App\Dominios\Reportes\Enums\FormatoReporte;
use App\Dominios\Reportes\Escritores\EscritorCsv;
use App\Dominios\Reportes\Escritores\EscritorPdf;
use App\Dominios\Reportes\Escritores\EscritorReporte;
use App\Dominios\Reportes\Escritores\EscritorXlsx;
use App\Dominios\Reportes\Escritores\MetadatosEscritura;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Dominios\Reportes\Permisos;
use App\Models\User;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Genera el archivo de una solicitud ya reclamada (estado procesando):
 *  1. Resuelve definición, diseño congelado, alcance de sucursales y permiso de PII del solicitante.
 *  2. Cuenta filas (progreso) y, en PDF, rechaza de inmediato si excede el límite.
 *  3. Lee en streaming desde la conexión de reportes (réplica) → ProcesadorFilas (grupos/subtotales)
 *     → escritor (XLSX/CSV/PDF) a un archivo temporal; cada `progreso_cada` filas actualiza el progreso
 *     y atiende la cancelación.
 *  4. Sube el archivo a empresas/{uuid}/reportes/{yyyy}/{mm}/{uuid}.{ext} del disco configurado,
 *     calcula sha256 y completa (auditoría + evento outbox reportes.reporte_completado).
 */
final class MotorReportes
{
    public function __construct(
        private readonly RegistroReportes $registro,
        private readonly ServicioSolicitudesReporte $solicitudes,
        private readonly ProcesadorFilas $procesador,
        private readonly ConfiguracionReportes $config,
        private readonly AlcanceReportes $alcance,
        private readonly Autorizador $autorizador,
    ) {}

    public function generar(SolicitudReporte $solicitud): void
    {
        $escritor = null;
        $temporal = null;
        try {
            $definicion = $this->registro->obtener($solicitud->tipo_reporte);
            /** @var User $usuario */
            $usuario = User::query()->findOrFail($solicitud->solicitado_por);
            $diseno = DisenoReporte::desdeArreglo($solicitud->diseno);
            $conexion = $solicitud->conexion_lectura;
            $empresa = app('db')->connection($conexion)->table('empresas')->where('id', $solicitud->empresa_id)
                ->first(['uuid', 'razon_social', 'nombre_comercial', 'rfc', 'zona_horaria']);
            if ($empresa === null) {
                throw new RuntimeException('Empresa inexistente.');
            }
            /** @var list<string>|null $pedidas */
            $pedidas = $solicitud->parametros['sucursales'] ?? null;
            $contexto = new ContextoReporte(
                empresaId: $solicitud->empresa_id,
                usuarioId: $usuario->id,
                parametros: $solicitud->parametros,
                conexion: $conexion,
                sucursales: $this->alcance->sucursales($usuario, $definicion->permiso(), $solicitud->empresa_id, $pedidas),
                orden: $diseno->orden,
                puedeVerPii: $this->autorizador->puede($usuario, Permisos::EXPORTACION_LENDUS_PII),
                zonaHoraria: (string) $empresa->zona_horaria,
            );

            $total = $definicion->contar($contexto);
            $this->solicitudes->fijarTotal($solicitud, $total);
            $limitePdf = $this->config->limiteFilasPdf();
            if ($solicitud->formato === FormatoReporte::Pdf && $total !== null && $total > $limitePdf) {
                throw new ErrorReportes('pdf_excede_limite', "El reporte tiene {$total} filas y el PDF admite hasta {$limitePdf}. Solicítelo en formato Excel (xlsx).", ['limite' => $limitePdf, 'filas' => $total]);
            }

            $temporal = $this->rutaTemporal($solicitud);
            $escritor = $this->escritor($solicitud->formato);
            $escritor->abrir($temporal, new MetadatosEscritura(
                diseno: $diseno,
                nombreHoja: $definicion->nombreHoja(),
                nombreReporte: $definicion->nombre(),
                empresaNombre: (string) $empresa->nombre_comercial,
                empresaRazonSocial: (string) $empresa->razon_social,
                empresaRfc: $empresa->rfc !== null ? (string) $empresa->rfc : null,
                generadoEn: CarbonImmutable::now((string) $empresa->zona_horaria),
                generadoPor: $usuario->name,
                filasTitulo: $diseno->layoutFijo ? $definicion->filasTitulo($contexto) : null,
                filtros: $this->resumenFiltros($solicitud->parametros),
                colorMarca: $this->config->colorMarca($solicitud->empresa_id),
                logoDataUri: $this->config->logo($solicitud->empresa_id),
                limitePdf: $limitePdf,
            ));

            $cada = $this->config->progresoCada();
            $procesados = 0;
            foreach ($this->procesador->procesar($definicion->filas($contexto), $diseno) as $evento) {
                $escritor->escribir($evento);
                if ($evento['tipo'] === 'fila' && ++$procesados % $cada === 0 && $this->solicitudes->actualizarProgreso($solicitud, $procesados)) {
                    $escritor->abortar();
                    $this->solicitudes->terminarCancelado($solicitud);

                    return;
                }
            }
            if ($this->solicitudes->actualizarProgreso($solicitud, $procesados)) {
                $escritor->abortar();
                $this->solicitudes->terminarCancelado($solicitud);

                return;
            }
            $escritor->cerrar();

            $ahora = CarbonImmutable::now();
            $extension = $solicitud->formato->value;
            $ruta = sprintf('empresas/%s/reportes/%s/%s/%s.%s', $empresa->uuid, $ahora->format('Y'), $ahora->format('m'), $solicitud->uuid, $extension);
            $sha = (string) hash_file('sha256', $temporal);
            $tamano = (int) filesize($temporal);
            $flujo = fopen($temporal, 'rb');
            if ($flujo === false || ! Storage::disk($solicitud->disco ?? $this->config->disco())->writeStream($ruta, $flujo)) {
                throw new RuntimeException('No se pudo guardar el archivo del reporte en el almacenamiento.');
            }
            if (is_resource($flujo)) {
                fclose($flujo);
            }

            $this->solicitudes->completar($solicitud, [
                'ruta' => $ruta,
                'nombre' => $solicitud->tipo_reporte.'_'.$ahora->setTimezone((string) $empresa->zona_horaria)->format('Ymd_His').'.'.$extension,
                'tamano' => $tamano,
                'sha256' => $sha,
                'procesados' => $procesados,
            ]);
        } catch (Throwable $e) {
            $escritor?->abortar();
            $mensaje = match (true) {
                $e instanceof ErrorReportes => $e->getMessage(),
                $e instanceof ValidationException => 'Parámetros inválidos: '.implode(' ', array_map(fn ($m) => implode(' ', (array) $m), $e->errors())),
                default => 'Ocurrió un error al generar el reporte. Intente de nuevo o contacte a soporte.',
            };
            if (! $e instanceof ErrorReportes) {
                Log::error('reportes.generacion_fallida', ['solicitud' => $solicitud->uuid, 'error' => $e->getMessage(), 'clase' => $e::class]);
            }
            $this->solicitudes->fallar($solicitud->id, $mensaje);
        } finally {
            if ($temporal !== null && is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    private function escritor(FormatoReporte $formato): EscritorReporte
    {
        return match ($formato) {
            FormatoReporte::Xlsx => new EscritorXlsx,
            FormatoReporte::Csv => new EscritorCsv,
            FormatoReporte::Pdf => new EscritorPdf(app(GeneradorPdf::class)),
        };
    }

    private function rutaTemporal(SolicitudReporte $s): string
    {
        $dir = storage_path('app/tmp/reportes');
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('No se pudo crear el directorio temporal de reportes.');
        }

        return $dir.DIRECTORY_SEPARATOR.$s->uuid.'.'.$s->formato->value;
    }

    /**
     * @param  array<string, mixed>  $parametros
     * @return list<array{0: string, 1: string}>
     */
    private function resumenFiltros(array $parametros): array
    {
        $r = [];
        foreach ($parametros as $clave => $valor) {
            $texto = is_array($valor) ? count($valor).' seleccionada(s)' : (is_bool($valor) ? ($valor ? 'Sí' : 'No') : (is_scalar($valor) ? (string) $valor : ''));
            $r[] = [ucfirst(str_replace('_', ' ', (string) $clave)), $texto];
        }

        return $r;
    }
}
