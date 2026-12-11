<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Riesgos\Enums\EstadoPolitica;
use App\Dominios\Riesgos\Enums\OperadorRiesgo;
use App\Dominios\Riesgos\Enums\VariableRiesgo;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\ServicioPoliticasRiesgo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Políticas de riesgo versionadas: CRUD de borradores, publicar, retirar y nueva versión.
 */
final class PoliticasRiesgoControlador extends ControladorRiesgos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_VER);
        $f = $request->validate(['estado' => ['nullable', Rule::in(EstadoPolitica::valores())], 'clave' => ['nullable', 'string', 'max:60']]);

        return response()->json(['data' => PoliticaRiesgo::query()->with('reglas')
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['clave'] ?? null, fn ($q, $v) => $q->where('clave', $v))
            ->orderBy('clave')->orderByDesc('version')->limit(500)->get()
            ->map(fn (PoliticaRiesgo $p) => Presentador::politica($p))->all()]);
    }

    public function show(Request $request, string $politica): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_VER);

        return response()->json(['data' => Presentador::politica($this->buscar($politica))]);
    }

    public function store(Request $request, ServicioPoliticasRiesgo $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::POLITICA_CREAR);
        $datos = $request->validate([
            'clave' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/'],
            'nombre' => ['required', 'string', 'max:150'],
            ...self::reglas(true),
        ]);
        $datos['producto_crediticio_id'] = $this->idProducto($datos['producto_uuid'] ?? null);
        unset($datos['producto_uuid']);

        return response()->json(['data' => Presentador::politica($servicio->crear($datos, $usuario->id))], 201);
    }

    public function update(Request $request, string $politica, ServicioPoliticasRiesgo $servicio): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_EDITAR);
        $datos = $request->validate(['nombre' => ['sometimes', 'string', 'max:150'], ...self::reglas(false)]);
        if (array_key_exists('producto_uuid', $datos)) {
            $datos['producto_crediticio_id'] = $this->idProducto($datos['producto_uuid']);
            unset($datos['producto_uuid']);
        }

        return response()->json(['data' => Presentador::politica($servicio->actualizar($this->buscar($politica), $datos))]);
    }

    public function publicar(Request $request, string $politica, ServicioPoliticasRiesgo $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::POLITICA_PUBLICAR);

        return response()->json(['data' => Presentador::politica($servicio->publicar($this->buscar($politica), $usuario->id))]);
    }

    public function retirar(Request $request, string $politica, ServicioPoliticasRiesgo $servicio): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_RETIRAR);

        return response()->json(['data' => Presentador::politica($servicio->retirar($this->buscar($politica)))]);
    }

    public function nuevaVersion(Request $request, string $politica, ServicioPoliticasRiesgo $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::POLITICA_CREAR);

        return response()->json(['data' => Presentador::politica($servicio->nuevaVersion($this->buscar($politica), $usuario->id))], 201);
    }

    /** @return array<string, mixed> */
    private static function reglas(bool $requeridas): array
    {
        return [
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'producto_uuid' => ['sometimes', 'nullable', 'uuid'],
            'resultado_dato_faltante' => ['sometimes', Rule::in(['revisar', 'rechazar'])],
            'reglas' => [$requeridas ? 'required' : 'sometimes', 'array', 'min:1', 'max:100'],
            'reglas.*.clave' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/'],
            'reglas.*.variable' => ['required', Rule::in(VariableRiesgo::valores())],
            'reglas.*.operador' => ['required', Rule::in(OperadorRiesgo::valores())],
            'reglas.*.valor' => ['required', 'string', 'regex:/^-?\d{1,18}(\.\d{1,12})?$/'],
            'reglas.*.resultado_incumplimiento' => ['required', Rule::in(['revisar', 'rechazar'])],
            'reglas.*.explicacion' => ['required', 'string', 'max:500'],
        ];
    }

    private function buscar(string $uuid): PoliticaRiesgo
    {
        return $this->porUuid(PoliticaRiesgo::class, $uuid, 'politica', fn ($q) => $q->with('reglas'));
    }
}
