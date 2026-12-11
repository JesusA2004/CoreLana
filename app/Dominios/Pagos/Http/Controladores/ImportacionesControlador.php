<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\FilaImportacionPago;
use App\Dominios\Pagos\Modelos\ImportacionPago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioImportacionPagos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** Importación masiva de pagos (nómina): subir → vista previa → confirmar → progreso. */
final class ImportacionesControlador extends ControladorPagos
{
    public function store(Request $request, ServicioImportacionPagos $servicio): JsonResponse
    {
        $d = $request->validate([
            'archivo' => ['required', 'file', 'max:20480', 'mimes:csv,txt,xlsx'],
            'medio' => ['nullable', 'string', 'max:40'],
            'operacion' => ['nullable', 'string', 'max:40'],
        ]);
        $usuario = $this->autorizar($request, Permisos::IMPORTACION_CREAR);
        /** @var UploadedFile $archivo */
        $archivo = $d['archivo'];
        $importacion = $servicio->previsualizar((string) $archivo->getRealPath(), $archivo->getClientOriginalName(), $usuario, $d['medio'] ?? 'descuento_nomina', $d['operacion'] ?? 'pago_contrato');

        return response()->json(['data' => $this->detalle($importacion)], $importacion->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $importacion): JsonResponse
    {
        $this->autorizar($request, Permisos::IMPORTACION_VER);

        return response()->json(['data' => $this->detalle($this->buscar($importacion))]);
    }

    public function confirmar(Request $request, string $importacion, ServicioImportacionPagos $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::IMPORTACION_CONFIRMAR);
        $modelo = $this->buscar($importacion);

        return $this->idempotente($request, 'pagos.importacion_confirmar', ['importacion' => $importacion], function () use ($servicio, $modelo, $usuario) {
            $i = $servicio->confirmar($modelo->uuid, $usuario);

            return [PresentadorPago::importacion($i), $i];
        }, 202);
    }

    /** @return array<string, mixed> */
    private function detalle(ImportacionPago $i): array
    {
        $errores = FilaImportacionPago::query()->where('importacion_id', $i->id)->where('valida', false)->orderBy('numero_fila')->limit(500)
            ->get(['numero_fila', 'numero_contrato', 'monto_texto', 'errores'])
            ->map(fn (FilaImportacionPago $f) => ['fila' => $f->numero_fila, 'numero_contrato' => $f->numero_contrato, 'monto' => $f->monto_texto, 'errores' => $f->errores ?? []])
            ->all();

        return PresentadorPago::importacion($i) + ['filas_con_error' => $errores];
    }

    private function buscar(string $uuid): ImportacionPago
    {
        return ImportacionPago::query()->where('uuid', $uuid)->first() ?? throw ErrorPago::noEncontrado('Importación');
    }
}
