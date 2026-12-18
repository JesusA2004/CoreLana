<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Creditos\Permisos as PermisosCreditos;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Búsqueda global de la paleta de comandos (docs/reportes.md, "Búsqueda global").
 *
 *  - Créditos (permiso creditos.credito.ver): número de contrato exacto o por prefijo (índice
 *    trigram creditos_numero_trgm y único (empresa_id, numero_contrato)), número de contrato del
 *    sistema anterior (exacto) o uuid del crédito.
 *  - Clientes (permiso personas.cliente.buscar): nombre normalizado contra
 *    personas.nombre_completo_busqueda (índice trigram personas_nombre_trgm). Nunca se descifra PII
 *    en SQL ni se devuelve CURP/RFC/teléfono: solo el nombre para mostrar (no sensible) y datos de rol.
 *
 * Cada grupo se limita a las sucursales del ámbito del usuario para su permiso; un grupo sin
 * permiso no aparece. Sin ningún permiso de búsqueda → 403.
 */
final class BusquedaGlobal
{
    public const LIMITE = 8;

    private const PERMISO_CLIENTES = 'personas.cliente.buscar';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AlcanceReportes $alcances,
    ) {}

    /**
     * @return array{consulta: string, grupos: list<array{tipo: string, etiqueta: string, resultados: list<array<string, mixed>>}>}
     */
    public function buscar(User $usuario, string $texto): array
    {
        $empresaId = $this->contexto->idRequerido();
        $texto = trim((string) preg_replace('/\s+/', ' ', $texto));
        $alcanceCreditos = $this->alcances->sucursalesOFalso($usuario, PermisosCreditos::CREDITO_VER, $empresaId);
        $alcanceClientes = $this->alcances->sucursalesOFalso($usuario, self::PERMISO_CLIENTES, $empresaId);
        if ($alcanceCreditos === false && $alcanceClientes === false) {
            throw new AuthorizationException('No tiene permiso para usar la búsqueda.');
        }

        $grupos = [];
        if ($alcanceCreditos !== false) {
            $grupos[] = ['tipo' => 'credito', 'etiqueta' => 'Créditos', 'resultados' => $this->creditos($empresaId, $texto, $alcanceCreditos)];
        }
        if ($alcanceClientes !== false) {
            $grupos[] = ['tipo' => 'cliente', 'etiqueta' => 'Clientes', 'resultados' => $this->clientes($empresaId, $texto, $alcanceClientes)];
        }

        return ['consulta' => $texto, 'grupos' => $grupos];
    }

    /**
     * @param  list<int>|null  $sucursales
     * @return list<array<string, mixed>>
     */
    private function creditos(int $empresaId, string $texto, ?array $sucursales): array
    {
        $q = DB::table('creditos as c')->join('personas as p', 'p.id', '=', 'c.persona_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'c.sucursal_id')
            ->where('c.empresa_id', $empresaId)
            ->when($sucursales !== null, fn ($w) => $w->whereIn('c.sucursal_id', $sucursales));

        if (Str::isUuid($texto)) {
            $q->where('c.uuid', Str::lower($texto));
        } elseif (preg_match('/^[A-Za-z0-9\/_.-]{3,21}$/', $texto) === 1) {
            $contrato = Str::upper($texto);
            $prefijo = addcslashes($contrato, '%_\\').'%';
            $q->where(fn ($w) => $w->where('c.numero_contrato', 'like', $prefijo)->orWhere('c.numero_contrato_origen', $texto))
                ->orderByRaw('CASE WHEN c.numero_contrato = ? OR c.numero_contrato_origen = ? THEN 0 ELSE 1 END', [$contrato, $texto]);
        } else {
            return [];
        }

        return array_values($q->orderBy('c.numero_contrato')->limit(self::LIMITE)
            ->get(['c.uuid', 'c.numero_contrato', 'c.estado', 'p.nombre_completo', 's.nombre as sucursal'])
            ->map(fn ($f) => [
                'tipo' => 'credito',
                'uuid' => (string) $f->uuid,
                'etiqueta' => (string) $f->numero_contrato,
                'subetiqueta' => trim($f->nombre_completo.' · '.self::estado((string) $f->estado).($f->sucursal ? ' · '.$f->sucursal : '')),
                'estado' => (string) $f->estado,
                'url' => '/creditos/'.$f->uuid,
                'api' => '/api/v1/creditos/'.$f->uuid,
            ])->all());
    }

    /**
     * @param  list<int>|null  $sucursales
     * @return list<array<string, mixed>>
     */
    private function clientes(int $empresaId, string $texto, ?array $sucursales): array
    {
        $nombre = HasherPii::nombreBusqueda($texto);
        if (mb_strlen($nombre) < 3 || preg_match('/\p{L}/u', $nombre) !== 1) {
            return [];
        }
        $comodin = '%'.addcslashes($nombre, '%_\\').'%';

        return array_values(DB::table('clientes as cl')->join('personas as p', 'p.id', '=', 'cl.persona_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'cl.sucursal_id')
            ->where('cl.empresa_id', $empresaId)->where('p.empresa_id', $empresaId)->where('p.estado', '<>', 'fusionada')
            ->when($sucursales !== null, fn ($w) => $w->whereIn('cl.sucursal_id', $sucursales))
            ->where(fn ($w) => $w->whereRaw('p.nombre_completo_busqueda % ?', [$nombre])->orWhere('p.nombre_completo_busqueda', 'like', $comodin))
            ->orderByRaw('similarity(p.nombre_completo_busqueda, ?) DESC', [$nombre])->orderBy('p.id')
            ->limit(self::LIMITE)
            ->get(['cl.uuid', 'p.uuid as persona_uuid', 'p.nombre_completo', 'cl.estado', 's.nombre as sucursal'])
            ->map(fn ($f) => [
                'tipo' => 'cliente',
                'uuid' => (string) $f->uuid,
                'persona_uuid' => (string) $f->persona_uuid,
                'etiqueta' => (string) $f->nombre_completo,
                'subetiqueta' => trim('Cliente '.$f->estado.($f->sucursal ? ' · '.$f->sucursal : '')),
                'estado' => (string) $f->estado,
                'url' => '/clientes/'.$f->uuid,
                'api' => '/api/v1/personas/clientes/'.$f->uuid,
            ])->all());
    }

    private static function estado(string $estado): string
    {
        return match ($estado) {
            'pendiente_desembolso' => 'Pendiente de desembolso', 'vigente' => 'Vigente', 'vencido' => 'Vencido',
            'liquidado' => 'Liquidado', 'castigado' => 'Castigado', 'reestructurado' => 'Reestructurado', 'cancelado' => 'Cancelado',
            default => $estado,
        };
    }
}
