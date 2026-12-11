<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Seguridad\Acciones\CrearDelegacion;
use App\Dominios\Seguridad\Acciones\RevocarDelegacion;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\Delegacion;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Delegaciones temporales: el actor (delegante) cede permisos que ÉL tiene a otro usuario de la
 * empresa (CrearDelegacion valida vigencia ≤ 90 días y permisos propios). Revocar: el delegante
 * siempre; otros con seguridad.delegacion.revocar.
 */
final class ControladorDelegaciones
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Autorizador $autorizador,
        private readonly ServicioTitulares $titulares,
    ) {}

    public function listar(Request $request): JsonResponse
    {
        $this->autorizador->verificar(self::usuario($request), 'seguridad.delegacion.ver');
        $soloVigentes = $request->boolean('solo_vigentes', true);

        $filas = DB::table('delegaciones as d')
            ->join('users as a', 'a.id', '=', 'd.delegante_id')
            ->join('users as b', 'b.id', '=', 'd.delegado_id')
            ->where('d.empresa_id', $this->contexto->idRequerido())
            ->when($soloVigentes, fn ($q) => $q->whereNull('d.revocada_en')->where('d.vigente_hasta', '>', now()))
            ->orderByDesc('d.id')->limit(500)
            ->get(['d.id', 'd.uuid', 'd.motivo', 'd.vigente_desde', 'd.vigente_hasta', 'd.revocada_en', 'a.uuid as delegante_uuid', 'b.uuid as delegado_uuid']);

        $permisos = DB::table('delegaciones_permisos as dp')->join('permissions as p', 'p.id', '=', 'dp.permission_id')
            ->whereIn('dp.delegacion_id', $filas->pluck('id'))->orderBy('p.name')->get(['dp.delegacion_id', 'p.name'])->groupBy('delegacion_id');

        return new JsonResponse(['data' => $filas->map(fn ($d) => [
            'uuid' => $d->uuid, 'delegante_uuid' => $d->delegante_uuid, 'delegado_uuid' => $d->delegado_uuid, 'motivo' => $d->motivo,
            'permisos' => ($permisos[$d->id] ?? collect())->pluck('name')->values(),
            'vigente_desde' => CarbonImmutable::parse((string) $d->vigente_desde)->toIso8601String(),
            'vigente_hasta' => CarbonImmutable::parse((string) $d->vigente_hasta)->toIso8601String(),
            'revocada_en' => $d->revocada_en === null ? null : CarbonImmutable::parse((string) $d->revocada_en)->toIso8601String(),
        ])->values()]);
    }

    public function crear(Request $request, CrearDelegacion $accion): JsonResponse
    {
        $actor = self::usuario($request);
        $datos = $request->validate([
            'delegado' => ['required', 'uuid'],
            'permisos' => ['required', 'array', 'min:1', 'max:200'],
            'permisos.*' => ['string', 'max:150'],
            'vigente_desde' => ['sometimes', 'nullable', 'date'],
            'vigente_hasta' => ['required', 'date', 'after:now'],
            'motivo' => ['required', 'string', 'min:3', 'max:300'],
        ]);
        $delegado = $this->titulares->resolver($datos['delegado']);

        if (! $this->titulares->perteneceAEmpresa($delegado, $this->contexto->idRequerido(), false)) {
            throw new ExcepcionApi(404, 'usuario_no_encontrado', 'El usuario no existe.');
        }

        if ($delegado->esSuperadministrador() && ! $actor->esSuperadministrador()) {
            throw new AutorizacionDenegada('titular_protegido', 'No puede administrar a un superadministrador de plataforma.');
        }

        /** @var list<string> $permisos */
        $permisos = array_values(array_unique($datos['permisos']));

        try {
            $delegacion = $accion->ejecutar($actor, $delegado, $permisos,
                isset($datos['vigente_desde']) ? CarbonImmutable::parse($datos['vigente_desde']) : CarbonImmutable::now(),
                CarbonImmutable::parse($datos['vigente_hasta']), $datos['motivo'], $actor);
        } catch (InvalidArgumentException $e) {
            throw new ExcepcionApi(422, 'delegacion_invalida', $e->getMessage());
        }

        return new JsonResponse(['data' => ['uuid' => $delegacion->uuid, 'delegado_uuid' => $delegado->uuid, 'permisos' => $permisos]], 201);
    }

    public function revocar(Request $request, string $delegacion, RevocarDelegacion $accion): JsonResponse
    {
        $modelo = Delegacion::query()->where('uuid', $delegacion)->whereNull('revocada_en')->first();

        if ($modelo === null) {
            throw new ExcepcionApi(404, 'delegacion_no_encontrada', 'La delegación no existe o ya fue revocada.');
        }

        $accion->ejecutar($modelo, self::usuario($request));

        return new JsonResponse(null, 204);
    }

    private static function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }
}
