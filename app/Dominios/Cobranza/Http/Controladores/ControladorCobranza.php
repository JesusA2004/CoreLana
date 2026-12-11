<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Controladores;

use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Database\Query\Builder as ContratoBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Cobranza: permiso por acción (Autorizador) en el ámbito de la sucursal del
 * crédito o de la empresa, listados filtrados por el alcance organizacional del usuario y búsqueda por uuid.
 */
abstract class ControladorCobranza
{
    public const REGLA_MONTO = ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

    public function __construct(
        protected readonly Autorizador $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): User
    {
        $usuario = $this->usuario($request);
        // null = "en algún lugar de la empresa" (los listados se filtran después por alcance).
        $this->autorizador->verificar($usuario, $permiso, $ambito, $monto);

        return $usuario;
    }

    /** Ámbito de toda la empresa (exige asignación de nivel empresa): configuración y periodos. */
    protected function ambitoEmpresa(): AmbitoOperacion
    {
        return AmbitoOperacion::empresa($this->contexto->idRequerido());
    }

    protected function credito(string $uuid): Credito
    {
        /** @var Credito|null $c */
        $c = Credito::query()->where('uuid', $uuid)->first();

        return $c ?? throw ErrorCobranza::noEncontrado('El crédito');
    }

    /**
     * Restringe un listado a las sucursales donde el usuario tiene el permiso (columna de sucursal dada).
     */
    protected function filtrarPorAlcance(ContratoBuilder $q, User $usuario, string $permiso, string $columnaSucursal): void
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return; // dobles de prueba: el permiso ya se verificó a nivel empresa
        }
        $a = $this->autorizador->alcance($usuario, $permiso);
        if ($a->total) {
            return;
        }
        $q->where(function ($w) use ($a, $columnaSucursal): void {
            $w->whereIn($columnaSucursal, $a->sucursales !== [] ? $a->sucursales : [0])
                ->orWhereIn($columnaSucursal, fn ($s) => $s->select('sucursal_id')->from('nodos_operativos')->whereIn('id', $a->nodos !== [] ? $a->nodos : [0]))
                ->orWhereIn($columnaSucursal, fn ($s) => $s->select('id')->from('sucursales')->whereIn('zona_id', $a->zonas !== [] ? $a->zonas : [0]))
                ->orWhereIn($columnaSucursal, fn ($s) => $s->select('s.id')->from('sucursales as s')->join('zonas as z', 'z.id', '=', 's.zona_id')
                    ->whereIn('z.region_id', $a->regiones !== [] ? $a->regiones : [0]));
        });
    }

    protected function usuarioId(string $uuid, string $campo): int
    {
        $id = User::query()->where('uuid', $uuid)
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('asignaciones_organizacionales as a')
                ->whereColumn('a.usuario_id', 'users.id')->where('a.empresa_id', $this->contexto->idRequerido())->where('a.activa', true))
            ->value('id');

        return $id !== null ? (int) $id : throw new ErrorCobranza('usuario_no_encontrado', "Usuario no encontrado ({$campo}).", [$campo => ['El usuario no existe o no pertenece a la empresa.']]);
    }

    protected function idPorUuid(string $tabla, ?string $uuid, string $campo): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $id = DB::table($tabla)->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorCobranza('referencia_invalida', "No existe {$campo}.", [$campo => ['No existe en la empresa.']]);
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(200, (int) $request->query('por_pagina', '50')));
    }
}
