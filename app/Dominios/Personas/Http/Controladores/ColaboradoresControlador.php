<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Http\Recursos\DatoPersonaRecurso;
use App\Dominios\Personas\Integraciones\People\SincronizadorColaboradores;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\Puesto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CRUD propio de colaboradores (independiente de People) + catálogo de puestos.
 */
final class ColaboradoresControlador extends Controller
{
    use AutorizaPersonas;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.colaborador.ver');
        $datos = $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoColaborador::class)],
            'numero_empleado' => ['nullable', 'string', 'max:40'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return DatoPersonaRecurso::collection(Colaborador::query()->with(['persona', 'puesto'])
            ->when($datos['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($datos['numero_empleado'] ?? null, fn ($q, $n) => $q->where('numero_empleado', $n))
            ->orderBy('uuid')->cursorPaginate($datos['por_pagina'] ?? 25));
    }

    public function store(Request $request, GestionarRoles $roles): JsonResponse
    {
        $this->autorizar($request, 'personas.colaborador.crear');
        $datos = $request->validate([
            'persona_uuid' => ['required', 'uuid'],
            'numero_empleado' => ['required', 'string', 'max:40'],
            'puesto_uuid' => ['nullable', 'uuid'],
            'fecha_alta' => ['nullable', 'date'],
            // Liga con la cuenta de acceso (Seguridad) y su sucursal: la baja del colaborador revoca sus
            // accesos, cajas y dispositivos y deja su cartera pendiente de traspaso.
            'usuario_uuid' => ['nullable', 'uuid'],
            'sucursal_uuid' => ['nullable', 'uuid'],
        ]);
        $persona = Persona::query()->where('uuid', $datos['persona_uuid'])->firstOrFail();
        $puestoId = isset($datos['puesto_uuid']) ? Puesto::query()->where('uuid', $datos['puesto_uuid'])->firstOrFail()->id : null;
        abort_if(Colaborador::query()->where('numero_empleado', $datos['numero_empleado'])->exists(), 409, 'El número de empleado ya existe.');
        $sucursalId = $this->sucursalId($datos['sucursal_uuid'] ?? null);
        $usuarioId = $this->usuarioId($datos['usuario_uuid'] ?? null, null);

        $colaborador = $roles->altaColaborador($persona, [
            'numero_empleado' => $datos['numero_empleado'],
            'puesto_id' => $puestoId,
            'fecha_alta' => $datos['fecha_alta'] ?? null,
            'usuario_id' => $usuarioId,
            'sucursal_id' => $sucursalId,
        ]);

        return (new DatoPersonaRecurso($colaborador->load(['persona', 'puesto'])))->response()->setStatusCode(201);
    }

    public function show(Request $request, Colaborador $colaborador): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.colaborador.ver', $colaborador->sucursal_id);

        return new DatoPersonaRecurso($colaborador->load(['persona', 'puesto']));
    }

    public function update(Request $request, Colaborador $colaborador, Auditoria $auditoria): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.colaborador.editar', $colaborador->sucursal_id);
        $datos = $request->validate([
            'numero_empleado' => ['sometimes', 'string', 'max:40'],
            'puesto_uuid' => ['sometimes', 'nullable', 'uuid'],
            'usuario_uuid' => ['sometimes', 'nullable', 'uuid'],
            'sucursal_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        if (array_key_exists('usuario_uuid', $datos)) {
            $colaborador->usuario_id = $this->usuarioId($datos['usuario_uuid'], $colaborador->id);
        }
        if (array_key_exists('sucursal_uuid', $datos)) {
            $colaborador->sucursal_id = $this->sucursalId($datos['sucursal_uuid']);
        }

        DB::transaction(function () use ($colaborador, $datos, $auditoria) {
            if (array_key_exists('puesto_uuid', $datos)) {
                $colaborador->puesto_id = $datos['puesto_uuid'] !== null ? Puesto::query()->where('uuid', $datos['puesto_uuid'])->firstOrFail()->id : null;
            }
            if (isset($datos['numero_empleado'])) {
                $colaborador->numero_empleado = $datos['numero_empleado'];
            }
            $cambios = $colaborador->getDirty();
            $colaborador->save();
            $auditoria->registrar('personas.colaborador.editado', $colaborador, null, ['campos' => array_keys($cambios)]);
        });

        return new DatoPersonaRecurso($colaborador->load(['persona', 'puesto']));
    }

    /** uuid de sucursal de la empresa → id (422 entendible si no existe). */
    private function sucursalId(?string $uuid): ?int
    {
        if ($uuid === null) {
            return null;
        }
        $id = Sucursal::query()->where('uuid', $uuid)->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['sucursal_uuid' => 'No encontramos esa sucursal en la empresa. Elige una sucursal de la lista.']);
        }

        return (int) $id;
    }

    /**
     * uuid de usuario → id: debe ser una cuenta interna con acceso a la empresa y no estar ligada a otro colaborador.
     */
    private function usuarioId(?string $uuid, ?int $colaboradorId): ?int
    {
        if ($uuid === null) {
            return null;
        }
        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        $id = User::query()->where('uuid', $uuid)->where('tipo_usuario', 'interno')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('asignaciones_organizacionales as a')
                ->whereColumn('a.usuario_id', 'users.id')->where('a.empresa_id', $empresaId))
            ->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['usuario_uuid' => 'Ese usuario no existe o no tiene acceso a esta empresa. Primero dale acceso en Seguridad.']);
        }
        $ocupado = Colaborador::query()->where('usuario_id', $id)->when($colaboradorId !== null, fn ($q) => $q->whereKeyNot($colaboradorId))->exists();
        if ($ocupado) {
            throw ValidationException::withMessages(['usuario_uuid' => 'Ese usuario ya está ligado a otro colaborador.']);
        }

        return (int) $id;
    }

    public function baja(Request $request, Colaborador $colaborador, GestionarRoles $roles): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.colaborador.dar_baja', $colaborador->sucursal_id);
        $datos = $request->validate([
            'fecha_baja' => ['required', 'date'],
            'motivo' => ['required', 'string', 'min:5', 'max:300'],
            'dejar_cartera_pendiente' => ['sometimes', 'boolean'],
        ]);
        // Al dar de baja se exige traspasar la cartera; con dejar_cartera_pendiente procede y queda pendiente de traspaso.
        $cartera = $colaborador->usuario_id !== null ? app(ServicioCartera::class)->creditosAsignadosA($colaborador->usuario_id) : 0;
        if ($cartera > 0 && ! ($datos['dejar_cartera_pendiente'] ?? false)) {
            throw ValidationException::withMessages(['dejar_cartera_pendiente' => "Esta persona todavía tiene {$cartera} ".($cartera === 1 ? 'crédito asignado' : 'créditos asignados').'. Antes de darla de baja, traspasa su cartera a otro gestor, o confirma que quede pendiente de traspaso.'])->status(409);
        }

        return new DatoPersonaRecurso($roles->bajaColaborador($colaborador, Carbon::parse($datos['fecha_baja']), $datos['motivo'])->load(['persona', 'puesto']));
    }

    public function reactivar(Request $request, Colaborador $colaborador, GestionarRoles $roles): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.colaborador.reactivar', $colaborador->sucursal_id);

        return new DatoPersonaRecurso($roles->reactivarColaborador($colaborador)->load(['persona', 'puesto']));
    }

    public function sincronizarPeople(Request $request, SincronizadorColaboradores $sincronizador, ContextoEmpresa $contexto): JsonResponse
    {
        $this->autorizar($request, 'personas.colaborador.sincronizar_people');

        return response()->json(['data' => $sincronizador->sincronizar($contexto->idRequerido())]);
    }

    public function puestos(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.puesto.ver');

        return DatoPersonaRecurso::collection(Puesto::query()->orderBy('uuid')->cursorPaginate(100));
    }

    public function crearPuesto(Request $request, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.puesto.gestionar');
        $datos = $request->validate([
            'clave' => ['required', 'string', 'max:40'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:500'],
        ]);
        abort_if(Puesto::query()->where('clave', $datos['clave'])->exists(), 409, 'La clave de puesto ya existe.');

        $puesto = DB::transaction(function () use ($datos, $auditoria) {
            $puesto = Puesto::create($datos);
            $auditoria->registrar('personas.puesto.creado', $puesto, null, $datos);

            return $puesto;
        });

        return (new DatoPersonaRecurso($puesto))->response()->setStatusCode(201);
    }

    public function editarPuesto(Request $request, Puesto $puesto, Auditoria $auditoria): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.puesto.gestionar');
        $datos = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:150'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:500'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($puesto, $datos, $auditoria) {
            $antes = $puesto->only(array_keys($datos));
            $puesto->fill($datos)->save();
            $auditoria->registrar('personas.puesto.editado', $puesto, $antes, $datos);
        });

        return new DatoPersonaRecurso($puesto);
    }
}
