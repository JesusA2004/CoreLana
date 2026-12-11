<?php

namespace App\Dominios\Productos\Http\Controladores;

use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\CrearVersionBorrador;
use App\Dominios\Productos\Acciones\EliminarVersionBorrador;
use App\Dominios\Productos\Acciones\PublicarVersion;
use App\Dominios\Productos\Acciones\RetirarVersion;
use App\Dominios\Productos\Acciones\SolicitarPublicacionVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Http\Recursos\VersionResumenRecurso;
use App\Dominios\Productos\Http\Solicitudes\VersionProductoSolicitud;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Permisos;
use App\Dominios\Productos\Servicios\TraductorConfiguracionMotor;
use App\Dominios\Productos\Servicios\ValidadorVersionProducto;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

final class VersionesProductoControlador extends Controller
{
    use AutorizaProductos;

    public function __construct(private readonly TraductorConfiguracionMotor $traductor) {}

    public function index(Request $request, ProductoCrediticio $producto): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::VERSION_VER);

        return VersionResumenRecurso::collection(
            $producto->versiones()->orderBy('uuid')->cursorPaginate($this->porPagina($request))
        );
    }

    /**
     * Crea el siguiente borrador (copia profunda de la versión vigente si existe).
     */
    public function store(Request $request, ProductoCrediticio $producto, CrearVersionBorrador $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_CREAR_BORRADOR);

        return $this->respuestaCompleta($accion->ejecutar($producto), 201);
    }

    /**
     * Crea un borrador copiando una versión publicada/retirada concreta.
     */
    public function clonar(Request $request, VersionProducto $version, CrearVersionBorrador $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_CLONAR);
        $version->loadMissing('producto');

        return $this->respuestaCompleta($accion->ejecutar($version->producto, $version), 201);
    }

    public function show(Request $request, VersionProducto $version): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_VER);

        return $this->respuestaCompleta($version);
    }

    public function update(VersionProductoSolicitud $request, VersionProducto $version, ActualizarVersionBorrador $accion): JsonResponse
    {
        $datos = $request->validated();
        if (array_key_exists('calendario_operativo', $datos)) {
            $datos['calendario_operativo_id'] = $this->idCalendario($datos['calendario_operativo']);
            unset($datos['calendario_operativo']);
        }

        return $this->respuestaCompleta($accion->ejecutar($version, $datos));
    }

    public function destroy(Request $request, VersionProducto $version, EliminarVersionBorrador $accion): Response
    {
        $this->autorizar($request, Permisos::VERSION_ELIMINAR_BORRADOR);
        $accion->ejecutar($version);

        return response()->noContent();
    }

    /**
     * Validación de completitud/consistencia sin publicar (200 con lista de errores).
     */
    public function validar(Request $request, VersionProducto $version, ValidadorVersionProducto $validador): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_VALIDAR);
        $errores = $validador->errores($version);

        return response()->json(['data' => ['publicable' => $errores === [], 'errores' => (object) $errores]]);
    }

    public function solicitarPublicacion(Request $request, VersionProducto $version, SolicitarPublicacionVersion $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_SOLICITAR_PUBLICACION);

        return $this->respuestaCompleta($accion->ejecutar($version, $this->usuario($request)));
    }

    public function publicar(Request $request, VersionProducto $version, PublicarVersion $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_PUBLICAR);

        return $this->respuestaCompleta($accion->ejecutar($version, $this->usuario($request)));
    }

    public function retirar(Request $request, VersionProducto $version, RetirarVersion $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::VERSION_RETIRAR);
        $datos = $request->validate(['motivo' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return $this->respuestaCompleta($accion->ejecutar($version, $this->usuario($request), $datos['motivo'] ?? null));
    }

    /**
     * Exporta la configuración completa (JSON descargable). Auditada.
     */
    public function exportar(Request $request, VersionProducto $version, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::PRODUCTO_EXPORTAR);
        DB::transaction(fn () => $auditoria->registrar('productos.version.exportada', $version));
        $version->loadMissing('producto');

        return response()->json(['data' => $this->traductor->aArreglo($version)])
            ->header('Content-Disposition', 'attachment; filename="producto-'.$version->producto->clave.'-v'.$version->numero_version.'.json"');
    }

    private function respuestaCompleta(VersionProducto $version, int $estado = 200): JsonResponse
    {
        $version = $version->fresh() ?? $version;

        return response()->json(['data' => [
            ...(new VersionResumenRecurso($version))->resolve(),
            'configuracion' => $this->traductor->aArreglo($version),
        ]], $estado);
    }

    private function idCalendario(?string $uuid): ?int
    {
        if ($uuid === null) {
            return null;
        }
        $id = CalendarioOperativo::query()->where('uuid', $uuid)->value('id');
        if ($id === null) {
            throw ErrorConfiguracionProducto::validacion(['calendario_operativo' => ['El calendario operativo no existe en la empresa.']]);
        }

        return (int) $id;
    }
}
