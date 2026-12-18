<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Originacion\Acciones\GestionarMotivosRechazo;
use App\Dominios\Originacion\Acciones\GestionarPlantillasContrato;
use App\Dominios\Originacion\Acciones\GestionarReglasEvaluacion;
use App\Dominios\Originacion\Enums\DecisionSugerida;
use App\Dominios\Originacion\Enums\OperadorRegla;
use App\Dominios\Originacion\Enums\VariableEvaluacion;
use App\Dominios\Originacion\Http\Recursos\Presentador;
use App\Dominios\Originacion\Modelos\MotivoRechazo;
use App\Dominios\Originacion\Modelos\ParametrosEvaluacion;
use App\Dominios\Originacion\Modelos\PlantillaContrato;
use App\Dominios\Originacion\Modelos\ReglaEvaluacion;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Productos\Http\Solicitudes\DecimalCadena;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reglas de pre-scoring, parámetros de evaluación y plantillas de contrato.
 */
final class ConfiguracionControlador extends ControladorOriginacion
{
    public function reglas(Request $request): JsonResponse
    {
        $this->autorizarConsulta($request, Permisos::REGLA_EVALUACION_VER);
        $todas = $request->boolean('incluir_retiradas');
        $reglas = ReglaEvaluacion::query()->when(! $todas, fn ($q) => $q->where('activa', true))->orderBy('prioridad')->orderBy('clave')->orderBy('version')->get();

        return response()->json(['data' => $reglas->map(fn (ReglaEvaluacion $r) => $this->regla($r))->values()->all()]);
    }

    public function publicarRegla(Request $request, GestionarReglasEvaluacion $accion): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::REGLA_EVALUACION_GESTIONAR);
        $v = $request->validate([
            'clave' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,59}$/'],
            'nombre' => ['required', 'string', 'max:200'],
            'variable' => ['required', Rule::enum(VariableEvaluacion::class)],
            'operador' => ['required', Rule::enum(OperadorRegla::class)],
            'valor' => ['required', 'string', 'regex:/^-?\d{1,18}(\.\d{1,12})?$/'],
            'puntaje' => ['sometimes', 'integer:strict'],
            'decision_sugerida' => ['sometimes', 'nullable', Rule::in([DecisionSugerida::Rechazar->value, DecisionSugerida::Revisar->value])],
            'prioridad' => ['sometimes', 'integer:strict', 'min:0'],
            'producto' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $datos = $v + ['producto_crediticio_id' => $this->id(ProductoCrediticio::class, $v['producto'] ?? null, 'producto')];
        unset($datos['producto']);

        return response()->json(['data' => $this->regla($accion->publicar($datos, $usuario))], 201);
    }

    public function retirarRegla(Request $request, ReglaEvaluacion $regla, GestionarReglasEvaluacion $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::REGLA_EVALUACION_GESTIONAR);

        return response()->json(['data' => $this->regla($accion->retirar($regla))]);
    }

    public function guardarParametros(Request $request, GestionarReglasEvaluacion $accion): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PARAMETROS_EVALUACION_GESTIONAR);
        $v = $request->validate([
            'producto' => ['sometimes', 'nullable', 'uuid'],
            'ratio_maximo_cuota_ingreso' => ['required', DecimalCadena::tasa()],
            'incluir_deudas_en_egresos' => ['sometimes', 'boolean'],
            'puntaje_minimo_sugerir_aprobar' => ['sometimes', 'integer:strict'],
            'distancia_maxima_visita_metros' => ['sometimes', DecimalCadena::monto()],
        ]);
        $datos = $v + ['producto_crediticio_id' => $this->id(ProductoCrediticio::class, $v['producto'] ?? null, 'producto')];
        unset($datos['producto']);
        $p = $accion->guardarParametros($datos, $usuario);

        return response()->json(['data' => $this->parametros($p)]);
    }

    public function plantillas(Request $request): JsonResponse
    {
        $this->autorizarConsulta($request, Permisos::PLANTILLA_CONTRATO_VER);
        $filas = PlantillaContrato::query()->orderByDesc('activa')->orderBy('codigo')->get();

        return response()->json(['data' => $filas->map(fn (PlantillaContrato $p) => $this->plantilla($p))->values()->all()]);
    }

    public function registrarPlantilla(Request $request, GestionarPlantillasContrato $accion): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PLANTILLA_CONTRATO_GESTIONAR);
        $v = $request->validate([
            'codigo' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,59}$/'],
            'version' => ['required', 'string', 'max:30'],
            'vista' => ['required', 'string', 'regex:/^pdf\.contratos\.[a-z0-9_.-]+$/'],
            'es_ejemplo' => ['sometimes', 'boolean'],
            'producto' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $datos = $v + ['producto_crediticio_id' => $this->id(ProductoCrediticio::class, $v['producto'] ?? null, 'producto')];
        unset($datos['producto']);

        return response()->json(['data' => $this->plantilla($accion->registrar($datos, $usuario))], 201);
    }

    public function motivosRechazo(Request $request): JsonResponse
    {
        $this->autorizarConsulta($request, Permisos::MOTIVO_RECHAZO_VER);
        $filas = MotivoRechazo::query()->when(! $request->boolean('incluir_inactivos'), fn ($q) => $q->where('activo', true))->orderBy('categoria')->orderBy('clave')->get();

        return response()->json(['data' => $filas->map(fn (MotivoRechazo $m) => $this->motivo($m))->values()->all()]);
    }

    public function crearMotivoRechazo(Request $request, GestionarMotivosRechazo $accion): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::MOTIVO_RECHAZO_GESTIONAR);
        $v = $request->validate([
            'clave' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/', Rule::unique('motivos_rechazo', 'clave')->where('empresa_id', $this->contexto->idRequerido())],
            'nombre' => ['required', 'string', 'max:200'],
            'categoria' => ['required', Rule::in(MotivoRechazo::CATEGORIAS)],
        ]);

        return response()->json(['data' => $this->motivo($accion->crear($v, $usuario))], 201);
    }

    public function actualizarMotivoRechazo(Request $request, MotivoRechazo $motivo, GestionarMotivosRechazo $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::MOTIVO_RECHAZO_GESTIONAR);
        $v = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:200'],
            'categoria' => ['sometimes', Rule::in(MotivoRechazo::CATEGORIAS)],
            'activo' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->motivo($accion->actualizar($motivo, $v))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function motivo(MotivoRechazo $m): array
    {
        return ['uuid' => $m->uuid, 'clave' => $m->clave, 'nombre' => $m->nombre, 'categoria' => $m->categoria, 'activo' => $m->activo];
    }

    /**
     * @return array<string, mixed>
     */
    private function regla(ReglaEvaluacion $r): array
    {
        return [
            'uuid' => $r->uuid, 'clave' => $r->clave, 'version' => $r->version, 'nombre' => $r->nombre,
            'variable' => $r->variable->value, 'operador' => $r->operador->value, 'valor' => Presentador::dec($r->valor),
            'puntaje' => $r->puntaje, 'decision_sugerida' => $r->decision_sugerida?->value, 'prioridad' => $r->prioridad,
            'activa' => $r->activa, 'retirada_en' => $r->retirada_en?->toIso8601String(),
            'producto' => $r->producto_crediticio_id === null ? null : ProductoCrediticio::query()->whereKey($r->producto_crediticio_id)->value('uuid'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parametros(ParametrosEvaluacion $p): array
    {
        return [
            'uuid' => $p->uuid,
            'producto' => $p->producto_crediticio_id === null ? null : ProductoCrediticio::query()->whereKey($p->producto_crediticio_id)->value('uuid'),
            'ratio_maximo_cuota_ingreso' => Presentador::dec($p->ratio_maximo_cuota_ingreso),
            'incluir_deudas_en_egresos' => $p->incluir_deudas_en_egresos,
            'puntaje_minimo_sugerir_aprobar' => $p->puntaje_minimo_sugerir_aprobar,
            'distancia_maxima_visita_metros' => Presentador::dec($p->distancia_maxima_visita_metros),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function plantilla(PlantillaContrato $p): array
    {
        return [
            'uuid' => $p->uuid, 'codigo' => $p->codigo, 'version' => $p->version, 'vista' => $p->vista,
            'es_ejemplo' => $p->es_ejemplo, 'activa' => $p->activa,
            'producto' => $p->producto_crediticio_id === null ? null : ProductoCrediticio::query()->whereKey($p->producto_crediticio_id)->value('uuid'),
        ];
    }
}
