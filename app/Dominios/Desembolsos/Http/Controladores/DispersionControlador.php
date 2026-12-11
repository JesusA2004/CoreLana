<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Http\Controladores;

use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Http\Recursos\PresentadorDesembolsos;
use App\Dominios\Desembolsos\Modelos\IntentoDesembolso;
use App\Dominios\Desembolsos\Modelos\LoteDispersion;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Desembolsos\Servicios\LayoutBancario;
use App\Dominios\Desembolsos\Servicios\ServicioDispersion;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dispersión bancaria: confirmación / consulta de intentos, layout de banca electrónica (exportar y
 * descargar) e importación del archivo de confirmación del banco.
 */
final class DispersionControlador extends ControladorDesembolsos
{
    public function confirmar(Request $request, string $intento, ServicioDispersion $servicio): JsonResponse
    {
        $d = $request->validate([
            'resultado' => ['required', Rule::in(['exitoso', 'rechazado'])],
            'clave_rastreo' => ['required_if:resultado,exitoso', 'nullable', 'string', 'max:40'],
            'motivo' => ['nullable', 'string', 'max:300'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $i = $servicio->confirmarManual($this->intento($intento), $this->usuario($request), $d['resultado'] === 'exitoso', $d['clave_rastreo'] ?? null, $d['motivo'] ?? null, $d['fecha'] ?? null);

        return response()->json(['data' => PresentadorDesembolsos::intento($i)]);
    }

    public function consultar(Request $request, string $intento, ServicioDispersion $servicio): JsonResponse
    {
        $i = $servicio->consultarIntento($this->intento($intento), $this->usuario($request));

        return response()->json(['data' => PresentadorDesembolsos::intento($i)]);
    }

    public function exportarLayout(Request $request, ServicioDispersion $servicio): JsonResponse
    {
        $clave = $this->clave($request);
        $d = $request->validate([
            'cuenta_bancaria' => ['required', 'uuid'],
            'solicitudes' => ['required', 'array', 'min:1', 'max:1000'],
            'solicitudes.*' => ['uuid', 'distinct'],
            'formato' => ['nullable', Rule::in(LayoutBancario::FORMATOS)],
        ]);
        $r = $servicio->exportarLayout($d['cuenta_bancaria'], array_values($d['solicitudes']), $this->usuario($request), $clave, $d['formato'] ?? 'csv');

        return response()->json(['data' => $r], $r['lote_uuid'] !== null ? 201 : 422);
    }

    public function descargarLayout(Request $request, string $lote): StreamedResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::LAYOUT_EXPORTAR);
        /** @var LoteDispersion|null $l */
        $l = LoteDispersion::query()->where('uuid', $lote)->first();
        if ($l === null) {
            throw new ErrorDesembolso('lote_no_encontrado', 'Lote de dispersión no encontrado.', null, 404);
        }
        app(Auditoria::class)->registrar('desembolsos.layout.descargar', $l);

        return Storage::disk($l->disco)->download($l->ruta, $l->folio.'.'.$l->formato);
    }

    public function importarConfirmacion(Request $request, ServicioDispersion $servicio): JsonResponse
    {
        $clave = $this->clave($request);
        $d = $request->validate([
            'archivo' => ['required_without:contenido', 'file', 'max:5120'],
            'contenido' => ['required_without:archivo', 'string', 'max:5000000'],
        ]);
        $archivo = $d['archivo'] ?? null;
        $contenido = $archivo instanceof UploadedFile ? (string) $archivo->get() : (string) $d['contenido'];

        return response()->json(['data' => $servicio->importarConfirmacion($contenido, $this->usuario($request), $clave)]);
    }

    private function intento(string $uuid): IntentoDesembolso
    {
        /** @var IntentoDesembolso|null $i */
        $i = IntentoDesembolso::query()->where('uuid', $uuid)->first();

        return $i ?? throw new ErrorDesembolso('intento_no_encontrado', 'Intento de dispersión no encontrado.', null, 404);
    }
}
