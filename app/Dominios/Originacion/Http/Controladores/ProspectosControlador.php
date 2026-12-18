<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\GestionarProspectos;
use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Enums\EstadoProspecto;
use App\Dominios\Originacion\Http\Recursos\ProspectoRecurso;
use App\Dominios\Originacion\Modelos\Prospecto;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Http\Solicitudes\DecimalCadena;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Models\User;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ProspectosControlador extends ControladorOriginacion
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->autorizarConsulta($request, Permisos::PROSPECTO_VER);
        $f = $request->validate([
            'estado' => ['sometimes', Rule::enum(EstadoProspecto::class)],
            'origen' => ['sometimes', Rule::in(Catalogos::ORIGENES_PROSPECTO)],
            'asignado_a' => ['sometimes', 'uuid'],
            'sucursal' => ['sometimes', 'uuid'],
        ]);

        $q = Prospecto::query()->with(['persona', 'cliente'])
            ->when(isset($f['estado']), fn ($q) => $q->where('estado', $f['estado']))
            ->when(isset($f['origen']), fn ($q) => $q->where('origen', $f['origen']))
            ->when(isset($f['asignado_a']), fn ($q) => $q->where('asignado_usuario_id', $this->idUsuario($f['asignado_a'], 'asignado_a')))
            ->when(isset($f['sucursal']), fn ($q) => $q->where('sucursal_id', $this->id(Sucursal::class, $f['sucursal'], 'sucursal')))
            ->orderByDesc('id');
        $this->filtrarPorAlcance($q, $usuario, Permisos::PROSPECTO_VER, 'prospectos.sucursal_id', 'prospectos.nodo_id');

        $pagina = $q->cursorPaginate($this->porPagina($request));

        return PrecargaUuids::durante($pagina->items(), ['asignado_usuario_id' => 'users'], fn () => ProspectoRecurso::collection($pagina)->response($request));
    }

    public function store(Request $request, GestionarProspectos $accion): JsonResponse
    {
        $v = $request->validate($this->reglas(true));
        $datos = $this->datos($v);
        $usuario = $this->autorizarEnSucursal($request, Permisos::PROSPECTO_CREAR, $datos['sucursal_id'] ?? null, $datos['nodo_id'] ?? null);

        return $this->idempotente($request, 'originacion.prospecto.crear', $v, function () use ($accion, $datos, $usuario) {
            $p = $accion->crear($datos, $usuario);

            return [['data' => (new ProspectoRecurso($p))->resolve()], $p];
        });
    }

    public function show(Request $request, Prospecto $prospecto): ProspectoRecurso
    {
        $this->autorizarProspecto($request, Permisos::PROSPECTO_VER, $prospecto);

        return new ProspectoRecurso($prospecto->load(['persona', 'cliente']));
    }

    public function update(Request $request, Prospecto $prospecto, GestionarProspectos $accion): ProspectoRecurso
    {
        $usuario = $this->autorizarProspecto($request, Permisos::PROSPECTO_EDITAR, $prospecto);
        $v = $request->validate($this->reglas(false) + ['estado' => ['sometimes', Rule::in([EstadoProspecto::Contactado->value, EstadoProspecto::Calificado->value])]]);

        return new ProspectoRecurso($accion->actualizar($prospecto, $this->datos($v) + array_intersect_key($v, ['estado' => 1]), $usuario));
    }

    public function descartar(Request $request, Prospecto $prospecto, GestionarProspectos $accion): ProspectoRecurso
    {
        $usuario = $this->autorizarProspecto($request, Permisos::PROSPECTO_DESCARTAR, $prospecto);
        $v = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:300']]);

        return new ProspectoRecurso($accion->descartar($prospecto, $v['motivo'], $usuario));
    }

    public function convertir(Request $request, Prospecto $prospecto, GestionarProspectos $accion): ProspectoRecurso
    {
        $usuario = $this->autorizarProspecto($request, Permisos::PROSPECTO_CONVERTIR, $prospecto);
        $v = $request->validate([
            'persona' => ['required_without:datos_persona', 'nullable', 'uuid'],
            'datos_persona' => ['required_without:persona', 'nullable', 'array'],
            'datos_persona.tipo' => ['required_with:datos_persona', Rule::in(['fisica'])],
            'datos_persona.nombres' => ['required_with:datos_persona', 'string', 'max:120'],
            'datos_persona.primer_apellido' => ['required_with:datos_persona', 'string', 'max:120'],
            'datos_persona.segundo_apellido' => ['sometimes', 'nullable', 'string', 'max:120'],
            'datos_persona.curp' => ['sometimes', 'nullable', 'string', 'size:18'],
            'datos_persona.fecha_nacimiento' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'segmento' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        return new ProspectoRecurso($accion->convertir($prospecto, [
            'persona_id' => $this->id(Persona::class, $v['persona'] ?? null, 'persona'),
            'persona' => $v['datos_persona'] ?? null,
            'segmento' => $v['segmento'] ?? null,
        ], $usuario)->load(['persona', 'cliente']));
    }

    private function autorizarProspecto(Request $request, string $permiso, Prospecto $p): User
    {
        return $this->autorizarEnSucursal($request, $permiso, $p->sucursal_id === null ? null : (int) $p->sucursal_id, $p->nodo_id === null ? null : (int) $p->nodo_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(bool $crear): array
    {
        $r = $crear ? 'required' : 'sometimes';

        return [
            'nombre_completo' => [$r, 'string', 'min:3', 'max:250'],
            'telefono' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9]{10,15}$/'],
            'correo' => ['sometimes', 'nullable', 'email', 'max:200'],
            'curp' => ['sometimes', 'nullable', 'string', 'size:18'],
            'origen' => [$r, Rule::in(Catalogos::ORIGENES_PROSPECTO)],
            'sucursal' => ['sometimes', 'nullable', 'uuid'],
            'nodo' => ['sometimes', 'nullable', 'uuid'],
            'asignado_a' => ['sometimes', 'nullable', 'uuid'],
            'producto' => ['sometimes', 'nullable', 'uuid'],
            'monto_interes' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'notas' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    private function datos(array $v): array
    {
        $mapa = [
            'nombre_completo' => fn ($x) => $x,
            'telefono' => fn ($x) => ['telefono_cifrado', $x],
            'correo' => fn ($x) => ['correo_cifrado', $x === null ? null : mb_strtolower((string) $x)],
            'curp' => fn ($x) => ['curp_cifrado', $x === null ? null : mb_strtoupper((string) $x)],
            'origen' => fn ($x) => $x,
            'sucursal' => fn ($x) => ['sucursal_id', $this->id(Sucursal::class, $x, 'sucursal')],
            'nodo' => fn ($x) => ['nodo_id', $this->id(NodoOperativo::class, $x, 'nodo')],
            'asignado_a' => fn ($x) => ['asignado_usuario_id', $this->idUsuario($x, 'asignado_a')],
            'producto' => fn ($x) => ['producto_crediticio_id', $this->id(ProductoCrediticio::class, $x, 'producto')],
            'monto_interes' => fn ($x) => $x,
            'notas' => fn ($x) => $x,
        ];
        $datos = [];
        foreach ($mapa as $campo => $f) {
            if (array_key_exists($campo, $v)) {
                $r = $f($v[$campo]);
                is_array($r) ? $datos[$r[0]] = $r[1] : $datos[$campo] = $r;
            }
        }

        return $datos;
    }
}
