<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Modelos\ResultadoGestion;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Catálogo de resultados de gestión por empresa. El catálogo base se instala al primer uso (idempotente:
 * INSERT … ON CONFLICT DO NOTHING); la empresa puede agregar resultados o desactivarlos (nunca borrar: las
 * gestiones guardan la referencia).
 */
final class CatalogoResultadosGestion
{
    /** Resultado al que se asigna una gestión offline con clave desconocida (nunca se descarta). */
    public const SIN_CLASIFICAR = 'otro';

    /** @var list<array{clave: string, nombre: string, es_contacto: bool, requiere_promesa: bool, requiere_siguiente_accion: bool, orden: int}> */
    public const BASE = [
        ['clave' => 'contactado', 'nombre' => 'Contactado', 'es_contacto' => true, 'requiere_promesa' => false, 'requiere_siguiente_accion' => false, 'orden' => 10],
        ['clave' => 'promesa', 'nombre' => 'Promesa de pago', 'es_contacto' => true, 'requiere_promesa' => true, 'requiere_siguiente_accion' => false, 'orden' => 20],
        ['clave' => 'pago', 'nombre' => 'Pagó', 'es_contacto' => true, 'requiere_promesa' => false, 'requiere_siguiente_accion' => false, 'orden' => 30],
        ['clave' => 'no_localizado', 'nombre' => 'No localizado', 'es_contacto' => false, 'requiere_promesa' => false, 'requiere_siguiente_accion' => true, 'orden' => 40],
        ['clave' => 'negativa', 'nombre' => 'Negativa de pago', 'es_contacto' => true, 'requiere_promesa' => false, 'requiere_siguiente_accion' => true, 'orden' => 50],
        ['clave' => 'domicilio_incorrecto', 'nombre' => 'Domicilio incorrecto', 'es_contacto' => false, 'requiere_promesa' => false, 'requiere_siguiente_accion' => true, 'orden' => 60],
        ['clave' => 'recado', 'nombre' => 'Dejó recado con tercero', 'es_contacto' => false, 'requiere_promesa' => false, 'requiere_siguiente_accion' => true, 'orden' => 70],
        ['clave' => 'fallecido', 'nombre' => 'Titular fallecido', 'es_contacto' => false, 'requiere_promesa' => false, 'requiere_siguiente_accion' => false, 'orden' => 80],
        ['clave' => self::SIN_CLASIFICAR, 'nombre' => 'Otro / sin clasificar', 'es_contacto' => false, 'requiere_promesa' => false, 'requiere_siguiente_accion' => false, 'orden' => 999],
    ];

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {}

    public function asegurar(): void
    {
        $empresaId = $this->contexto->idRequerido();
        $ahora = now();
        foreach (self::BASE as $r) {
            DB::table('resultados_gestion')->insertOrIgnore($r + [
                'uuid' => (string) Str::uuid7(), 'empresa_id' => $empresaId, 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        }
    }

    public function porClave(string $clave): ?ResultadoGestion
    {
        $this->asegurar();

        /** @var ResultadoGestion|null $r */
        $r = ResultadoGestion::query()->where('clave', $clave)->first();

        return $r;
    }

    public function sinClasificar(): ResultadoGestion
    {
        return $this->porClave(self::SIN_CLASIFICAR) ?? throw ErrorCobranza::noEncontrado('Resultado de gestión');
    }

    /** @return list<ResultadoGestion> */
    public function activos(): array
    {
        $this->asegurar();

        return array_values(ResultadoGestion::query()->where('activo', true)->orderBy('orden')->orderBy('clave')->get()->all());
    }

    /**
     * @param  array{clave?: string, nombre?: string, es_contacto?: bool, requiere_promesa?: bool, requiere_siguiente_accion?: bool, activo?: bool, orden?: int}  $datos
     */
    public function guardar(?ResultadoGestion $resultado, array $datos, User $usuario): ResultadoGestion
    {
        $this->asegurar();

        return DB::transaction(function () use ($resultado, $datos, $usuario): ResultadoGestion {
            $antes = $resultado?->only(['clave', 'nombre', 'es_contacto', 'requiere_promesa', 'requiere_siguiente_accion', 'activo', 'orden']);
            if ($resultado === null) {
                if (ResultadoGestion::query()->where('clave', $datos['clave'] ?? '')->exists()) {
                    throw new ErrorCobranza('resultado_duplicado', 'Ya existe un resultado con esa clave.', null, 409);
                }
                $resultado = new ResultadoGestion;
                $resultado->clave = (string) ($datos['clave'] ?? '');
            }
            unset($datos['clave']);
            if ($resultado->clave === self::SIN_CLASIFICAR && ($datos['activo'] ?? true) === false) {
                throw new ErrorCobranza('resultado_protegido', 'El resultado "otro" no se puede desactivar: recibe las gestiones offline sin clasificar.');
            }
            $resultado->fill($datos)->save();
            $this->auditoria->registrar('cobranza.resultado_gestion.guardado', $resultado, $antes, $resultado->only(['clave', 'nombre', 'es_contacto', 'requiere_promesa', 'requiere_siguiente_accion', 'activo', 'orden']), ['usuario_id' => $usuario->id]);

            return $resultado;
        });
    }
}
