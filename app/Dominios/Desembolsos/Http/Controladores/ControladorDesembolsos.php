<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Http\Controladores;

use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de los controladores de Desembolsos: usuario autenticado, Idempotency-Key obligatoria (428) en
 * operaciones de dinero, búsqueda por uuid (nunca id) y sucursales visibles por alcance.
 * La autorización por acción y ámbito la hacen los servicios (Autorizador) en el backend.
 */
abstract class ControladorDesembolsos
{
    /** Monto como cadena decimal con máximo 2 decimales (un número JSON se rechaza). */
    public const REGLA_MONTO = ['string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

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

    protected function clave(Request $request): string
    {
        $clave = trim((string) $request->header('Idempotency-Key', ''));
        if ($clave === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        return $clave;
    }

    protected function solicitud(string $uuid): SolicitudDesembolso
    {
        /** @var SolicitudDesembolso|null $s */
        $s = SolicitudDesembolso::query()->where('uuid', $uuid)->first();

        return $s ?? throw ErrorDesembolso::noEncontrada();
    }

    protected function desembolso(string $uuid): Desembolso
    {
        /** @var Desembolso|null $d */
        $d = Desembolso::query()->where('uuid', $uuid)->first();

        return $d ?? throw new ErrorDesembolso('desembolso_no_encontrado', 'Desembolso no encontrado.', null, 404);
    }

    /**
     * Sucursales visibles (null = todas) según el alcance del usuario para el permiso.
     *
     * @return list<int>|null
     */
    protected function sucursalesVisibles(User $usuario, string $permiso): ?array
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return null;
        }
        $alcance = $this->autorizador->alcance($usuario, $permiso);
        if ($alcance->total) {
            return null;
        }
        $ids = array_map('intval', FiltroAlcance::sucursales($alcance)->where('empresa_id', $this->contexto->idRequerido())->pluck('id')->all());

        return array_values(array_unique(array_merge($ids, array_map('intval', DB::table('nodos_operativos')->whereIn('id', $alcance->nodos === [] ? [0] : $alcance->nodos)->pluck('sucursal_id')->all()))));
    }
}
