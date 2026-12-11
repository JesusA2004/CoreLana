<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Originacion\Acciones\GestionarGarantiasAvales;
use App\Dominios\Originacion\Acciones\GestionarVisitas;
use App\Dominios\Originacion\Acciones\RegistrarEstudioSocioeconomico;
use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Http\Recursos\Presentador;
use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\Garantia;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VisitaInvestigacion;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Personas\Modelos\Documento;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Dominios\Productos\Http\Solicitudes\DecimalCadena;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Estudio socioeconómico, visitas de investigación (PostGIS), avales y garantías.
 */
final class InvestigacionControlador extends ControladorOriginacion
{
    public function estudio(Request $request, SolicitudCredito $solicitud, RegistrarEstudioSocioeconomico $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::EXPEDIENTE_CAPTURAR, $solicitud);
        $monto = ['required', DecimalCadena::monto()];
        $v = $request->validate([
            'ingreso_principal_mensual' => $monto,
            'otros_ingresos_mensuales' => ['sometimes', DecimalCadena::monto()],
            'gastos_familiares_mensuales' => $monto,
            'renta_vivienda_mensual' => ['sometimes', DecimalCadena::monto()],
            'pagos_deudas_mensuales' => ['sometimes', DecimalCadena::monto()],
            'otros_egresos_mensuales' => ['sometimes', DecimalCadena::monto()],
            'fuente_ingresos' => ['required', Rule::in(Catalogos::FUENTES_INGRESO)],
            'ocupacion' => ['sometimes', 'nullable', 'string', 'max:150'],
            'giro_negocio' => ['sometimes', 'nullable', 'string', 'max:150'],
            'antiguedad_negocio_meses' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'antiguedad_empleo_meses' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'tipo_vivienda' => ['sometimes', 'nullable', Rule::in(Catalogos::TIPOS_VIVIENDA)],
            'anios_residencia' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'dependientes_economicos' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'escolaridad' => ['sometimes', 'nullable', 'string', 'max:60'],
            'observaciones' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);

        return response()->json(['data' => Presentador::estudio($accion->ejecutar($solicitud, $v, $usuario))], 201);
    }

    public function programarVisita(Request $request, SolicitudCredito $solicitud, GestionarVisitas $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::VISITA_PROGRAMAR, $solicitud);
        $v = $request->validate([
            'tipo' => ['required', Rule::in(Catalogos::TIPOS_VISITA)],
            'programada_para' => ['required', 'date'],
            'investigador' => ['required', 'uuid'],
            'domicilio' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $visita = $accion->programar($solicitud, [
            'tipo' => $v['tipo'],
            'programada_para' => $v['programada_para'],
            'investigador_usuario_id' => (int) $this->idUsuario($v['investigador'], 'investigador'),
            'domicilio_id' => $this->id(Domicilio::class, $v['domicilio'] ?? null, 'domicilio'),
        ], $usuario);

        return response()->json(['data' => Presentador::visita($visita)], 201);
    }

    public function registrarVisita(Request $request, VisitaInvestigacion $visita, GestionarVisitas $accion): JsonResponse
    {
        /** @var SolicitudCredito $s */
        $s = SolicitudCredito::query()->findOrFail($visita->solicitud_credito_id);
        $usuario = $this->autorizarSolicitud($request, Permisos::VISITA_REGISTRAR, $s);
        $coordenada = ['required_with:latitud,longitud', 'string', 'numeric', 'regex:/^-?\d{1,3}(\.\d{1,8})?$/'];
        $v = $request->validate([
            'resultado' => ['required', Rule::in(Catalogos::RESULTADOS_VISITA)],
            'realizada_en' => ['sometimes', 'date'],
            'observaciones' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'latitud' => [...$coordenada, 'between:-90,90'],
            'longitud' => [...$coordenada, 'between:-180,180'],
            'precision_metros' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'origen_ubicacion' => ['required_with:latitud', Rule::in(Catalogos::ORIGENES_UBICACION)],
            'evidencias' => ['sometimes', 'array', 'max:30'],
            'evidencias.*.tipo' => ['required', Rule::in(Catalogos::TIPOS_EVIDENCIA)],
            'evidencias.*.ruta' => ['required', 'string', 'max:500'],
            'evidencias.*.mime' => ['required', 'string', 'max:100'],
            'evidencias.*.tamano_bytes' => ['required', 'integer:strict', 'min:1'],
            'evidencias.*.hash_sha256' => ['required', 'string', 'regex:/^[0-9a-fA-F]{64}$/'],
            'evidencias.*.capturada_en' => ['sometimes', 'date'],
            'evidencias.*.descripcion' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => Presentador::visita($accion->registrarResultado($visita, $v, $usuario))]);
    }

    public function cancelarVisita(Request $request, VisitaInvestigacion $visita, GestionarVisitas $accion): JsonResponse
    {
        /** @var SolicitudCredito $s */
        $s = SolicitudCredito::query()->findOrFail($visita->solicitud_credito_id);
        $usuario = $this->autorizarSolicitud($request, Permisos::VISITA_PROGRAMAR, $s);
        $v = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:1000']]);

        return response()->json(['data' => Presentador::visita($accion->cancelar($visita, $usuario, $v['motivo']))]);
    }

    public function agregarAval(Request $request, SolicitudCredito $solicitud, GestionarGarantiasAvales $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::AVAL_GESTIONAR, $solicitud);
        $v = $request->validate(['relacion' => ['required', 'uuid']]);
        /** @var RelacionPersona $relacion */
        $relacion = RelacionPersona::query()->findOrFail($this->id(RelacionPersona::class, $v['relacion'], 'relacion'));
        $aval = $accion->agregarAval($solicitud, $relacion, $usuario);

        return response()->json(['data' => Presentador::aval($aval->load('persona'))], 201);
    }

    public function retirarAval(Request $request, AvalSolicitud $aval, GestionarGarantiasAvales $accion): JsonResponse
    {
        /** @var SolicitudCredito $s */
        $s = SolicitudCredito::query()->findOrFail($aval->solicitud_credito_id);
        $usuario = $this->autorizarSolicitud($request, Permisos::AVAL_GESTIONAR, $s);

        return response()->json(['data' => Presentador::aval($accion->retirarAval($aval, $usuario)->load('persona'))]);
    }

    public function agregarGarantia(Request $request, SolicitudCredito $solicitud, GestionarGarantiasAvales $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::GARANTIA_GESTIONAR, $solicitud);
        $v = $request->validate([
            'tipo' => ['required', Rule::in(Catalogos::TIPOS_GARANTIA)],
            'descripcion' => ['required', 'string', 'max:1000'],
            'valor_estimado' => ['required', DecimalCadena::monto()],
            'valor_avaluo' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'moneda' => ['sometimes', 'string', 'size:3'],
            'propietario' => ['sometimes', 'nullable', 'uuid'],
            'documentos' => ['sometimes', 'array', 'max:20'],
            'documentos.*' => ['uuid'],
        ]);
        $documentos = array_values(array_map(fn ($u) => (int) $this->id(Documento::class, (string) $u, 'documentos'), $v['documentos'] ?? []));
        $garantia = $accion->agregarGarantia($solicitud, [
            'tipo' => $v['tipo'],
            'descripcion' => $v['descripcion'],
            'valor_estimado' => $v['valor_estimado'],
            'valor_avaluo' => $v['valor_avaluo'] ?? null,
            'moneda' => $v['moneda'] ?? null,
            'propietario_persona_id' => $this->id(Persona::class, $v['propietario'] ?? null, 'propietario'),
            'documentos' => $documentos,
        ], $usuario);

        return response()->json(['data' => Presentador::garantia($garantia)], 201);
    }

    public function retirarGarantia(Request $request, Garantia $garantia, GestionarGarantiasAvales $accion): JsonResponse
    {
        /** @var SolicitudCredito $s */
        $s = SolicitudCredito::query()->findOrFail($garantia->solicitud_credito_id);
        $usuario = $this->autorizarSolicitud($request, Permisos::GARANTIA_GESTIONAR, $s);

        return response()->json(['data' => Presentador::garantia($accion->retirarGarantia($garantia, $usuario))]);
    }
}
