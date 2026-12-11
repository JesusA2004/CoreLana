<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Personas\Enums\TipoConsentimiento;
use App\Dominios\Personas\Enums\TipoRelacion;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Http\Recursos\DatoPersonaRecurso;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Contacto;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Personas\Modelos\Identificacion;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\Referencia;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Domicilios, contactos, identificaciones, referencias, relaciones y consentimientos
 * de una persona. Todo cambio se audita sin PII completa.
 */
final class DatosPersonaControlador extends Controller
{
    use AutorizaPersonas;

    /** @var array<string, class-string<Model>> */
    private const MODELOS = [
        'domicilios' => Domicilio::class,
        'contactos' => Contacto::class,
        'identificaciones' => Identificacion::class,
        'referencias' => Referencia::class,
        'relaciones' => RelacionPersona::class,
        'consentimientos' => Consentimiento::class,
    ];

    /** @var array<string, string> */
    private const PERMISO_VER = [
        'domicilios' => 'personas.domicilio.ver',
        'contactos' => 'personas.contacto.ver',
        'identificaciones' => 'personas.identificacion.ver',
        'referencias' => 'personas.referencia.ver',
        'relaciones' => 'personas.relacion.ver',
        'consentimientos' => 'personas.consentimiento.ver',
    ];

    public function index(Request $request, Persona $persona, string $tipo): AnonymousResourceCollection
    {
        abort_unless(isset(self::MODELOS[$tipo]), 404);
        $this->autorizar($request, self::PERMISO_VER[$tipo]);
        $this->resolverSensibles($request, in_array($tipo, ['contactos', 'identificaciones', 'referencias'], true) ? $persona : null);

        $modelo = self::MODELOS[$tipo];

        return DatoPersonaRecurso::collection($modelo::query()->where('persona_id', $persona->id)->orderBy('uuid')->cursorPaginate(50));
    }

    public function guardarDomicilio(Request $request, Persona $persona, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.domicilio.gestionar');
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(['particular', 'laboral', 'negocio', 'fiscal', 'correspondencia', 'otro'])],
            'calle' => ['required', 'string', 'max:200'],
            'numero_exterior' => ['nullable', 'string', 'max:30'],
            'numero_interior' => ['nullable', 'string', 'max:30'],
            'colonia' => ['nullable', 'string', 'max:150'],
            'codigo_postal' => ['nullable', 'string', 'regex:/^\d{5}$/'],
            'localidad' => ['nullable', 'string', 'max:150'],
            'municipio' => ['nullable', 'string', 'max:150'],
            'estado' => ['nullable', 'string', 'max:100'],
            'pais' => ['nullable', 'string', 'size:2'],
            'entre_calles' => ['nullable', 'string', 'max:300'],
            'referencias' => ['nullable', 'string', 'max:500'],
            'tipo_vivienda' => ['nullable', 'string', 'max:30'],
            'anios_residencia' => ['nullable', 'integer', 'min:0', 'max:120'],
            'latitud' => ['nullable', 'required_with:longitud', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'required_with:latitud', 'numeric', 'between:-180,180'],
            'precision_metros' => ['nullable', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'origen_ubicacion' => ['nullable', 'required_with:latitud', Rule::in(['gps_dispositivo', 'geocodificacion', 'captura_manual'])],
            'consentimiento_uuid' => ['nullable', 'required_with:latitud', 'uuid'],
        ]);

        $domicilio = DB::transaction(function () use ($persona, $datos, $auditoria) {
            $consentimientoId = null;
            if (isset($datos['latitud'])) {
                $consentimiento = Consentimiento::query()->where('uuid', $datos['consentimiento_uuid'])
                    ->where('persona_id', $persona->id)->where('tipo', TipoConsentimiento::Geolocalizacion->value)
                    ->whereNull('revocado_en')->first();
                if ($consentimiento === null) {
                    throw new ReglaNegocioPersonas('La ubicación requiere un consentimiento de geolocalización vigente de la persona.');
                }
                $consentimientoId = $consentimiento->id;
            }

            $campos = collect($datos)->except(['latitud', 'longitud', 'consentimiento_uuid'])->all();
            if ($consentimientoId === null) {
                unset($campos['precision_metros'], $campos['origen_ubicacion']);
            }
            $domicilio = Domicilio::create($campos + ['persona_id' => $persona->id, 'consentimiento_id' => $consentimientoId]);
            if ($consentimientoId !== null) {
                $domicilio->fijarUbicacion((string) $datos['latitud'], (string) $datos['longitud']);
            }
            $auditoria->registrar('personas.domicilio.creado', $domicilio, null, ['persona_uuid' => $persona->uuid, 'con_ubicacion' => $consentimientoId !== null]);

            return $domicilio;
        });

        return (new DatoPersonaRecurso($domicilio))->response()->setStatusCode(201);
    }

    public function guardarContacto(Request $request, Persona $persona, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.contacto.gestionar');
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(['celular', 'telefono_fijo', 'correo', 'whatsapp', 'otro'])],
            'valor' => ['required', 'string', 'max:200', Rule::when($request->input('tipo') === 'correo', ['email'], ['regex:/^\+?[0-9 ()-]{7,20}$/'])],
            'etiqueta' => ['nullable', 'string', 'max:60'],
            'principal' => ['nullable', 'boolean'],
        ]);

        $contacto = $this->crearAuditado($auditoria, 'personas.contacto.creado', fn () => Contacto::create([
            'persona_id' => $persona->id,
            'tipo' => $datos['tipo'],
            'valor_cifrado' => $datos['tipo'] === 'correo' ? mb_strtolower($datos['valor']) : $datos['valor'],
            'etiqueta' => $datos['etiqueta'] ?? null,
            'principal' => (bool) ($datos['principal'] ?? false),
        ]), ['persona_uuid' => $persona->uuid, 'tipo' => $datos['tipo']]);

        return (new DatoPersonaRecurso($contacto))->response()->setStatusCode(201);
    }

    public function guardarIdentificacion(Request $request, Persona $persona, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.identificacion.gestionar');
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(['ine', 'pasaporte', 'cedula_profesional', 'licencia', 'forma_migratoria', 'otra'])],
            'numero' => ['required', 'string', 'max:60'],
            'emisor' => ['nullable', 'string', 'max:120'],
            'emitida_en' => ['nullable', 'date'],
            'vigente_hasta' => ['nullable', 'date'],
            'principal' => ['nullable', 'boolean'],
        ]);

        $identificacion = $this->crearAuditado($auditoria, 'personas.identificacion.creada', fn () => Identificacion::create([
            'persona_id' => $persona->id,
            'numero_cifrado' => $datos['numero'],
        ] + collect($datos)->except('numero')->all()), ['persona_uuid' => $persona->uuid, 'tipo' => $datos['tipo']]);

        return (new DatoPersonaRecurso($identificacion))->response()->setStatusCode(201);
    }

    public function guardarReferencia(Request $request, Persona $persona, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.referencia.gestionar');
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(['personal', 'familiar', 'laboral', 'comercial'])],
            'nombre' => ['required', 'string', 'max:250'],
            'parentesco' => ['nullable', 'string', 'max:60'],
            'telefono' => ['nullable', 'string', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'anios_conocerse' => ['nullable', 'integer', 'min:0', 'max:100'],
            'persona_referencia_uuid' => ['nullable', 'uuid'],
        ]);

        $referencia = $this->crearAuditado($auditoria, 'personas.referencia.creada', fn () => Referencia::create([
            'persona_id' => $persona->id,
            'persona_referencia_id' => isset($datos['persona_referencia_uuid']) ? Persona::query()->where('uuid', $datos['persona_referencia_uuid'])->firstOrFail()->id : null,
            'tipo' => $datos['tipo'],
            'nombre' => $datos['nombre'],
            'parentesco' => $datos['parentesco'] ?? null,
            'telefono_cifrado' => $datos['telefono'] ?? null,
            'anios_conocerse' => $datos['anios_conocerse'] ?? null,
            'resultado_verificacion' => 'pendiente',
        ]), ['persona_uuid' => $persona->uuid, 'tipo' => $datos['tipo']]);

        return (new DatoPersonaRecurso($referencia))->response()->setStatusCode(201);
    }

    public function guardarRelacion(Request $request, Persona $persona, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.relacion.gestionar');
        $datos = $request->validate([
            'tipo' => ['required', Rule::enum(TipoRelacion::class)],
            'persona_relacionada_uuid' => ['required', 'uuid', Rule::notIn([$persona->uuid])],
            'detalle' => ['nullable', 'string', 'max:120'],
            'porcentaje' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'vigente_desde' => ['nullable', 'date'],
        ]);
        $relacionada = Persona::query()->where('uuid', $datos['persona_relacionada_uuid'])->firstOrFail();
        abort_if(RelacionPersona::query()->where(['persona_id' => $persona->id, 'persona_relacionada_id' => $relacionada->id, 'tipo' => $datos['tipo'], 'vigente' => true])->exists(), 409, 'La relación ya existe.');

        $relacion = $this->crearAuditado($auditoria, 'personas.relacion.creada', fn () => RelacionPersona::create([
            'persona_id' => $persona->id,
            'persona_relacionada_id' => $relacionada->id,
            'tipo' => $datos['tipo'],
            'detalle' => $datos['detalle'] ?? null,
            'porcentaje' => $datos['porcentaje'] ?? null,
            'vigente_desde' => $datos['vigente_desde'] ?? Carbon::today(),
            'creado_por' => $this->usuario($request)->id,
        ]), ['persona_uuid' => $persona->uuid, 'relacionada_uuid' => $relacionada->uuid, 'tipo' => $datos['tipo']]);

        return (new DatoPersonaRecurso($relacion))->response()->setStatusCode(201);
    }

    public function cerrarRelacion(Request $request, RelacionPersona $relacion, Auditoria $auditoria): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.relacion.gestionar');
        DB::transaction(function () use ($relacion, $auditoria) {
            $relacion->forceFill(['vigente' => false, 'vigente_hasta' => Carbon::today()])->save();
            $auditoria->registrar('personas.relacion.cerrada', $relacion);
        });

        return new DatoPersonaRecurso($relacion);
    }

    public function registrarConsentimiento(Request $request, Persona $persona, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.consentimiento.registrar');
        $datos = $request->validate([
            'tipo' => ['required', Rule::enum(TipoConsentimiento::class)],
            'version_texto' => ['required', 'string', 'max:30'],
            'texto' => ['required', 'string', 'max:20000'],
            'medio' => ['required', Rule::in(['firma_autografa', 'firma_electronica', 'app', 'web', 'verbal_grabado'])],
            'otorgado_en' => ['nullable', 'date', 'before_or_equal:now'],
            'evidencia' => ['nullable', 'array'],
            'evidencia.documento_uuid' => ['nullable', 'uuid'],
            'evidencia.dispositivo_id' => ['nullable', 'string', 'max:100'],
        ]);

        $consentimiento = $this->crearAuditado($auditoria, 'personas.consentimiento.registrado', fn () => Consentimiento::create([
            'persona_id' => $persona->id,
            'tipo' => $datos['tipo'],
            'version_texto' => $datos['version_texto'],
            'hash_texto' => hash('sha256', $datos['texto']),
            'medio' => $datos['medio'],
            'otorgado_en' => $datos['otorgado_en'] ?? Carbon::now(),
            'evidencia' => ($datos['evidencia'] ?? []) + ['ip' => $request->ip()],
            'registrado_por' => $this->usuario($request)->id,
        ]), ['persona_uuid' => $persona->uuid, 'tipo' => $datos['tipo'], 'version' => $datos['version_texto']]);

        return (new DatoPersonaRecurso($consentimiento))->response()->setStatusCode(201);
    }

    public function revocarConsentimiento(Request $request, Consentimiento $consentimiento, Auditoria $auditoria): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.consentimiento.revocar');
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:300']]);
        abort_if($consentimiento->revocado_en !== null, 409, 'El consentimiento ya fue revocado.');

        DB::transaction(function () use ($consentimiento, $datos, $auditoria) {
            $consentimiento->forceFill(['revocado_en' => Carbon::now(), 'motivo_revocacion' => $datos['motivo']])->save();
            $auditoria->registrar('personas.consentimiento.revocado', $consentimiento, null, ['motivo' => $datos['motivo']]);
        });

        return new DatoPersonaRecurso($consentimiento);
    }

    /**
     * @template T of Model
     *
     * @param  \Closure(): T  $crear
     * @param  array<string, mixed>  $metadatos
     * @return T
     */
    private function crearAuditado(Auditoria $auditoria, string $accion, \Closure $crear, array $metadatos): Model
    {
        return DB::transaction(function () use ($auditoria, $accion, $crear, $metadatos) {
            $modelo = $crear();
            $auditoria->registrar($accion, $modelo, null, $metadatos);

            return $modelo;
        });
    }
}
